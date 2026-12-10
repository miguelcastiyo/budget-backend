<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Auth\AuthIdentityRepository;
use App\Auth\AuthService;
use App\Auth\GoogleTokenVerifier;
use App\Auth\InvitationRepository;
use App\Auth\PasswordCredentialRepository;
use App\Auth\PasswordPolicy;
use App\Auth\SessionIssuer;
use App\Core\Config;
use App\Http\HttpException;
use App\Http\Request;
use App\Http\Response;
use App\Mail\InviteEmailTemplate;
use App\Mail\Mailer;
use App\Security\AuditLogger;
use App\Support\Str;
use App\Support\UserProfileRules;
use PDO;

final class InvitationController
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly AuthService $auth,
        private readonly GoogleTokenVerifier $googleTokens,
        private readonly Mailer $mailer,
        private readonly Config $config,
        private readonly AuditLogger $audit,
        private readonly AuthIdentityRepository $identities,
        private readonly PasswordCredentialRepository $passwords,
        private readonly InvitationRepository $invitations,
        private readonly SessionIssuer $sessions
    ) {
    }

    public function create(Request $request): Response
    {
        $ctx = $this->auth->requireAuth($request);
        $this->auth->requireRole($ctx, ['owner']);

        $payload = $request->json();
        $inviteeName = trim((string) ($payload['invitee_name'] ?? ''));
        $email = trim((string) ($payload['email'] ?? ''));
        $role = (string) ($payload['role'] ?? '');
        $expiresAtInput = trim((string) ($payload['expires_at'] ?? ''));
        $emailSubject = trim((string) ($payload['email_subject'] ?? ''));
        $emailBody = trim((string) ($payload['email_body'] ?? ''));
        $authMethod = 'google_or_password';

        if ($inviteeName === '' || strlen($inviteeName) > 120) {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Request validation failed', [
                ['field' => 'invitee_name', 'message' => 'is required and must be 120 characters or fewer'],
            ]);
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Request validation failed', [
                ['field' => 'email', 'message' => 'must be a valid email'],
            ]);
        }
        if (!in_array($role, ['admin', 'member'], true)) {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Request validation failed', [
                ['field' => 'role', 'message' => 'must be admin or member'],
            ]);
        }
        if ($emailSubject === '' || strlen($emailSubject) > 160) {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Request validation failed', [
                ['field' => 'email_subject', 'message' => 'is required and must be 160 characters or fewer'],
            ]);
        }
        if ($emailBody === '' || strlen($emailBody) > 5000) {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Request validation failed', [
                ['field' => 'email_body', 'message' => 'is required and must be 5000 characters or fewer'],
            ]);
        }

        $expiresAt = $this->parseInviteExpiry($expiresAtInput);

        $inviteId = Str::randomId('inv');
        $inviteToken = Str::randomHex(24);
        $inviteTokenHash = Str::hashSha256($inviteToken);

        $sql = <<<'SQL'
INSERT INTO invitations (
  invite_id,
  invite_token_hash,
  invitee_name,
  email,
  role,
  auth_method,
  invited_by_user_id,
  email_subject,
  email_body,
  status,
  expires_at
)
VALUES (
  :invite_id,
  :invite_token_hash,
  :invitee_name,
  :email,
  :role,
  :auth_method,
  :invited_by_user_id,
  :email_subject,
  :email_body,
  'pending',
  :expires_at
)
SQL;

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':invite_id' => $inviteId,
            ':invite_token_hash' => $inviteTokenHash,
            ':invitee_name' => $inviteeName,
            ':email' => strtolower($email),
            ':role' => $role,
            ':auth_method' => $authMethod,
            ':invited_by_user_id' => $ctx->userId(),
            ':email_subject' => $emailSubject,
            ':email_body' => $emailBody,
            ':expires_at' => $expiresAt,
        ]);

        try {
            $this->sendInviteEmail(
                toEmail: strtolower($email),
                inviteToken: $inviteToken,
                expiresAt: $expiresAt,
                inviteeName: $inviteeName,
                subject: $emailSubject,
                body: $emailBody
            );
        } catch (\Throwable $e) {
            $cleanup = $this->pdo->prepare('DELETE FROM invitations WHERE invite_id = :invite_id');
            $cleanup->execute([':invite_id' => $inviteId]);
            throw $e;
        }

        $this->audit->record(
            $request,
            $ctx->userId(),
            $ctx->authType,
            'invitation.created',
            'invitation',
            $inviteId,
            [
                'email' => strtolower($email),
                'role' => $role,
                'invitee_name' => $inviteeName,
                'expires_at' => $expiresAt,
            ]
        );

        return Response::json([
            'invite_id' => $inviteId,
            'invitee_name' => $inviteeName,
            'email' => strtolower($email),
            'role' => $role,
            'status' => 'pending',
            'expires_at' => $expiresAt,
            'created_at' => gmdate('Y-m-d H:i:s'),
            'accepted_at' => null,
        ], 201);
    }

    public function list(Request $request): Response
    {
        $ctx = $this->auth->requireAuth($request);
        $this->auth->requireRole($ctx, ['owner']);

        $stmt = $this->pdo->prepare(
            "SELECT i.invite_id, i.invitee_name, i.email, i.role, i.status, i.expires_at, i.accepted_at, i.created_at,
                    i.accepted_by_user_id, u.display_name AS accepted_user_name, u.role AS accepted_user_role,
                    u.is_active AS accepted_user_active
             FROM invitations i
             LEFT JOIN users u ON u.id = i.accepted_by_user_id
             WHERE i.invited_by_user_id = :owner_id
             ORDER BY i.created_at DESC, i.id DESC"
        );
        $stmt->execute([':owner_id' => $ctx->userId()]);
        $rows = $stmt->fetchAll();

        $items = array_map(fn(array $row): array => [
            'invite_id' => (string) $row['invite_id'],
            'invitee_name' => (string) $row['invitee_name'],
            'email' => (string) $row['email'],
            'role' => (string) $row['role'],
            'status' => $this->invitationStatus($row),
            'expires_at' => (string) $row['expires_at'],
            'created_at' => (string) $row['created_at'],
            'accepted_at' => $row['accepted_at'] !== null ? (string) $row['accepted_at'] : null,
            'accepted_user_id' => $row['accepted_by_user_id'] !== null ? (string) $row['accepted_by_user_id'] : null,
            'accepted_user_name' => $row['accepted_user_name'] !== null ? (string) $row['accepted_user_name'] : null,
            'accepted_user_role' => $row['accepted_user_role'] !== null ? (string) $row['accepted_user_role'] : null,
            'accepted_user_active' => $row['accepted_user_active'] !== null ? (bool) $row['accepted_user_active'] : null,
        ], $rows);

        return Response::json(['items' => $items]);
    }

    /** @param array{invite_id:string} $params */
    public function revoke(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireAuth($request);
        $this->auth->requireRole($ctx, ['owner']);

        $inviteId = trim((string) ($params['invite_id'] ?? ''));
        if ($inviteId === '') {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Request validation failed', [
                ['field' => 'invite_id', 'message' => 'is required'],
            ]);
        }

        $lookup = $this->pdo->prepare(
            'SELECT invite_id, email, role, status, expires_at FROM invitations WHERE invite_id = :invite_id LIMIT 1'
        );
        $lookup->execute([':invite_id' => $inviteId]);
        $invitation = $lookup->fetch();

        if (!$invitation) {
            throw new HttpException(404, 'NOT_FOUND', 'Invitation not found');
        }

        $status = $this->invitationStatus($invitation);
        if ($status !== 'pending') {
            throw new HttpException(404, 'NOT_FOUND', 'Invitation not found');
        }

        $stmt = $this->pdo->prepare(
            "UPDATE invitations SET status = 'revoked' WHERE invite_id = :invite_id AND status = 'pending' AND expires_at > UTC_TIMESTAMP()"
        );
        $stmt->execute([':invite_id' => $inviteId]);

        if ($stmt->rowCount() === 0) {
            throw new HttpException(404, 'NOT_FOUND', 'Invitation not found');
        }

        $this->audit->record(
            $request,
            $ctx->userId(),
            $ctx->authType,
            'invitation.revoked',
            'invitation',
            $inviteId,
            [
                'email' => (string) $invitation['email'],
                'role' => (string) $invitation['role'],
                'prior_status' => $status,
            ]
        );

        return Response::noContent();
    }

    /** @param array{invite_id:string} $params */
    public function deleteAccount(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireAuth($request);
        $this->auth->requireRole($ctx, ['owner']);

        $inviteId = trim((string) ($params['invite_id'] ?? ''));
        if ($inviteId === '') {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Request validation failed', [
                ['field' => 'invite_id', 'message' => 'is required'],
            ]);
        }

        $lookup = $this->pdo->prepare(
            "SELECT i.id, i.invite_id, i.email, i.status, i.accepted_by_user_id,
                    u.role AS accepted_user_role, u.is_active AS accepted_user_active
             FROM invitations i
             LEFT JOIN users u ON u.id = i.accepted_by_user_id
             WHERE i.invite_id = :invite_id AND i.invited_by_user_id = :owner_id
             LIMIT 1
             FOR UPDATE"
        );

        $this->pdo->beginTransaction();
        try {
            $lookup->execute([':invite_id' => $inviteId, ':owner_id' => $ctx->userId()]);
            $invitation = $lookup->fetch();

            if (!$invitation || (string) $invitation['status'] !== 'accepted' || $invitation['accepted_by_user_id'] === null) {
                throw new HttpException(404, 'NOT_FOUND', 'Invited account not found');
            }

            $acceptedUserId = (int) $invitation['accepted_by_user_id'];
            if ((string) ($invitation['accepted_user_role'] ?? '') === 'owner') {
                throw new HttpException(403, 'FORBIDDEN', 'Owner accounts cannot be deleted from invites');
            }

            if ((int) ($invitation['accepted_user_active'] ?? 0) === 0) {
                throw new HttpException(404, 'NOT_FOUND', 'Invited account not found');
            }

            $revokeSessions = $this->pdo->prepare('UPDATE user_sessions SET revoked_at = COALESCE(revoked_at, UTC_TIMESTAMP()) WHERE user_id = :user_id AND revoked_at IS NULL');
            $revokeSessions->execute([':user_id' => $acceptedUserId]);

            $deactivate = $this->pdo->prepare('UPDATE users SET is_active = 0, updated_at = CURRENT_TIMESTAMP WHERE id = :user_id AND role <> \'owner\' AND is_active = 1');
            $deactivate->execute([':user_id' => $acceptedUserId]);
            if ($deactivate->rowCount() !== 1) {
                throw new HttpException(409, 'CONFLICT', 'Invited account could not be deleted');
            }

            $this->audit->record(
                $request,
                $ctx->userId(),
                $ctx->authType,
                'invited_account.deactivated',
                'user',
                (string) $acceptedUserId,
                [
                    'invite_id' => $inviteId,
                    'email' => (string) $invitation['email'],
                ]
            );

            $this->pdo->commit();
            return Response::noContent();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function preview(Request $request): Response
    {
        $inviteToken = trim((string) ($request->query['invite_token'] ?? ''));

        if ($inviteToken === '') {
            throw new HttpException(422, 'VALIDATION_ERROR', 'invite_token is required', [
                ['field' => 'invite_token', 'message' => 'is required'],
            ]);
        }

        $invitation = $this->invitations->findActiveByToken($inviteToken);
        $email = (string) $invitation['email'];

        return Response::json([
            'invite_id' => (string) $invitation['invite_id'],
            'invitee_name' => (string) $invitation['invitee_name'],
            'email' => $email,
            'preferred_auth_provider' => $this->preferredInviteAuthProvider($email),
        ]);
    }

    public function acceptPassword(Request $request): Response
    {
        $payload = $request->json();

        $inviteToken = trim((string) ($payload['invite_token'] ?? ''));
        $displayName = trim((string) ($payload['display_name'] ?? ''));
        $password = (string) ($payload['password'] ?? '');
        $clientType = (string) ($payload['client_type'] ?? 'web');

        if ($inviteToken === '' || $displayName === '') {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Request validation failed');
        }
        PasswordPolicy::assertAcceptable($password);
        if (!in_array($clientType, ['web', 'native'], true)) {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Request validation failed', [
                ['field' => 'client_type', 'message' => 'must be web or native'],
            ]);
        }

        $invitation = $this->invitations->findActiveByToken($inviteToken);
        $email = (string) $invitation['email'];

        $exists = $this->pdo->prepare('SELECT id FROM users WHERE email = :email LIMIT 1');
        $exists->execute([':email' => $email]);
        if ($exists->fetch()) {
            throw new HttpException(409, 'CONFLICT', 'User already exists for this invitation email');
        }

        $this->pdo->beginTransaction();
        try {
            $insertUser = $this->pdo->prepare(
                'INSERT INTO users (email, display_name, email_verified, role, financial_privacy_state) VALUES (:email, :display_name, 1, :role, \'vault_setup_required\')'
            );
            $passwordHash = PasswordPolicy::hash($password);
            $insertUser->execute([
                ':email' => $email,
                ':display_name' => $displayName,
                ':role' => (string) $invitation['role'],
            ]);

            $userId = (int) $this->pdo->lastInsertId();
            $this->passwords->create($userId, $passwordHash);
            $this->invitations->markAccepted((int) $invitation['id'], $userId);
            $this->audit->record(
                $request,
                $userId,
                'session',
                'invitation.accepted',
                'invitation',
                (string) $invitation['invite_id'],
                [
                    'accepted_user_id' => (string) $userId,
                    'email' => $email,
                    'role' => (string) $invitation['role'],
                    'auth_method' => 'password',
                ]
            );

            $session = $this->sessions->create($userId, $clientType, $request);

            $this->pdo->commit();

            return $this->sessions->respond($userId, $session, $clientType, 201);
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function acceptGoogle(Request $request): Response
    {
        $payload = $request->json();

        $inviteToken = trim((string) ($payload['invite_token'] ?? ''));
        $googleIdToken = trim((string) ($payload['google_id_token'] ?? ''));
        $displayName = trim((string) ($payload['display_name'] ?? ''));
        $clientType = (string) ($payload['client_type'] ?? 'web');

        if ($inviteToken === '' || $googleIdToken === '') {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Request validation failed');
        }
        if (!in_array($clientType, ['web', 'native'], true)) {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Request validation failed', [
                ['field' => 'client_type', 'message' => 'must be web or native'],
            ]);
        }

        $googleIdentity = $this->googleTokens->verifyIdToken($googleIdToken);
        $invitation = $this->invitations->findActiveByToken($inviteToken);
        $googleAvatarUrl = UserProfileRules::normalizeAvatarUrl($googleIdentity['picture'] ?? null);

        if (strtolower((string) $invitation['email']) !== strtolower($googleIdentity['email'])) {
            throw new HttpException(409, 'CONFLICT', 'Google email does not match invite email');
        }

        $exists = $this->pdo->prepare('SELECT id FROM users WHERE email = :email LIMIT 1');
        $exists->execute([':email' => strtolower($googleIdentity['email'])]);
        if ($exists->fetch()) {
            throw new HttpException(409, 'CONFLICT', 'User already exists for this invitation email');
        }

        $resolvedDisplayName = $displayName !== ''
            ? $displayName
            : $this->resolveGoogleDisplayName(
                $googleIdentity['name'] ?? null,
                strtolower((string) $googleIdentity['email']),
                (string) $invitation['invitee_name']
            );

        $this->pdo->beginTransaction();
        try {
            $insertUser = $this->pdo->prepare(
                'INSERT INTO users (email, display_name, avatar_url, email_verified, role, financial_privacy_state) VALUES (:email, :display_name, :avatar_url, 1, :role, \'vault_setup_required\')'
            );
            $insertUser->execute([
                ':email' => strtolower($googleIdentity['email']),
                ':display_name' => $resolvedDisplayName,
                ':avatar_url' => $googleAvatarUrl,
                ':role' => (string) $invitation['role'],
            ]);

            $userId = (int) $this->pdo->lastInsertId();
            $this->identities->createGoogle($userId, (string) $googleIdentity['subject'], strtolower((string) $googleIdentity['email']), true);
            $this->invitations->markAccepted((int) $invitation['id'], $userId);
            $this->audit->record(
                $request,
                $userId,
                'session',
                'invitation.accepted',
                'invitation',
                (string) $invitation['invite_id'],
                [
                    'accepted_user_id' => (string) $userId,
                    'email' => strtolower((string) $googleIdentity['email']),
                    'role' => (string) $invitation['role'],
                    'auth_method' => 'google',
                ]
            );

            $session = $this->sessions->create($userId, $clientType, $request);

            $this->pdo->commit();

            return $this->sessions->respond($userId, $session, $clientType, 201);
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    private function parseInviteExpiry(string $expiresAtInput): string
    {
        if ($expiresAtInput === '') {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Request validation failed', [
                ['field' => 'expires_at', 'message' => 'is required'],
            ]);
        }

        try {
            $expiresAt = new \DateTimeImmutable($expiresAtInput);
        } catch (\Exception) {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Request validation failed', [
                ['field' => 'expires_at', 'message' => 'must be a valid date-time'],
            ]);
        }

        $expiresAt = $expiresAt->setTimezone(new \DateTimeZone('UTC'));
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $max = $now->modify('+30 days');

        if ($expiresAt <= $now) {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Request validation failed', [
                ['field' => 'expires_at', 'message' => 'must be in the future'],
            ]);
        }

        if ($expiresAt > $max) {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Request validation failed', [
                ['field' => 'expires_at', 'message' => 'must be within 30 days'],
            ]);
        }

        return $expiresAt->format('Y-m-d H:i:s');
    }

    private function sendInviteEmail(
        string $toEmail,
        string $inviteToken,
        string $expiresAt,
        string $inviteeName,
        string $subject,
        string $body
    ): void
    {
        $appUrl = rtrim((string) $this->config->get('APP_URL', 'http://localhost:8000'), '/');
        $inviteUrl = $appUrl . '/invite/' . rawurlencode($inviteToken);
        $formattedExpiresAt = InviteEmailTemplate::formatPacificExpiry($expiresAt);

        $text = implode(PHP_EOL, [
            $body,
            '',
            'Accept invitation: ' . $inviteUrl,
            'Expires ' . $formattedExpiresAt,
            '',
            'If this was not expected, you can ignore this email.',
        ]);

        $html = InviteEmailTemplate::render($inviteUrl, $expiresAt, $inviteeName, $body);

        $this->mailer->send($toEmail, $subject, $text, $html);
    }

    /** @param array<string,mixed> $row */
    private function invitationStatus(array $row): string
    {
        $status = (string) ($row['status'] ?? 'pending');
        if ($status === 'pending' && strtotime((string) ($row['expires_at'] ?? '') . ' UTC') <= time()) {
            return 'expired';
        }

        return $status;
    }

    private function preferredInviteAuthProvider(string $email): string
    {
        $normalizedEmail = strtolower(trim($email));
        $domain = substr(strrchr($normalizedEmail, '@') ?: '', 1);

        // Keep invite branching deterministic: Gmail addresses default to Google, everything else defaults to password setup.
        if (in_array($domain, ['gmail.com', 'googlemail.com'], true)) {
            return 'google';
        }

        return 'password';
    }

    private function resolveGoogleDisplayName(?string $googleName, string $email, string $inviteeName = ''): string
    {
        $candidate = trim((string) ($googleName ?? ''));
        if ($candidate !== '') {
            return $candidate;
        }

        $candidate = trim($inviteeName);
        if ($candidate !== '') {
            return $candidate;
        }

        $localPart = explode('@', $email, 2)[0] ?? '';
        $normalized = preg_replace('/[._-]+/', ' ', $localPart);
        $normalized = trim((string) $normalized);
        if ($normalized === '') {
            return 'Budget User';
        }

        return ucwords($normalized);
    }
}
