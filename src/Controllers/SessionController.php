<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Auth\AuthIdentityRepository;
use App\Auth\AuthService;
use App\Auth\GoogleTokenVerifier;
use App\Auth\InvitationRepository;
use App\Auth\PasskeyService;
use App\Auth\PasswordCredentialRepository;
use App\Auth\SessionIssuer;
use App\Http\HttpException;
use App\Http\Request;
use App\Http\Response;
use App\Security\AuditLogger;
use App\Support\Str;
use App\Support\UserProfileRules;
use PDO;

final class SessionController
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly AuthService $auth,
        private readonly GoogleTokenVerifier $googleTokens,
        private readonly AuditLogger $audit,
        private readonly AuthIdentityRepository $identities,
        private readonly PasswordCredentialRepository $passwords,
        private readonly InvitationRepository $invitations,
        private readonly SessionIssuer $sessions,
        private readonly ?PasskeyService $passkeys = null
    ) {
    }

    public function passwordSignIn(Request $request): Response
    {
        $payload = $request->json();

        $email = strtolower(trim((string) ($payload['email'] ?? '')));
        $password = (string) ($payload['password'] ?? '');
        $clientType = (string) ($payload['client_type'] ?? 'web');

        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $password === '') {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Request validation failed');
        }
        if (!in_array($clientType, ['web', 'native'], true)) {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Request validation failed', [
                ['field' => 'client_type', 'message' => 'must be web or native'],
            ]);
        }

        $stmt = $this->pdo->prepare('SELECT id FROM users WHERE email = :email AND is_active = 1 LIMIT 1');
        $stmt->execute([':email' => $email]);
        $user = $stmt->fetch();
        if (!$user) {
            throw new HttpException(401, 'UNAUTHENTICATED', 'Invalid email or password');
        }

        $credential = $this->passwords->findForUser((int) $user['id']);
        if (!$credential || !password_verify($password, (string) $credential['password_hash'])) throw new HttpException(401, 'UNAUTHENTICATED', 'Invalid email or password');

        $this->passwords->markUsed((int) $user['id']);
        $session = $this->sessions->create((int) $user['id'], $clientType, $request);
        return $this->sessions->respond((int) $user['id'], $session, $clientType);
    }

    public function googleSignIn(Request $request): Response
    {
        $payload = $request->json();

        $googleIdToken = trim((string) ($payload['google_id_token'] ?? ''));
        $inviteToken = trim((string) ($payload['invite_token'] ?? ''));
        $clientType = (string) ($payload['client_type'] ?? 'web');

        if ($googleIdToken === '') {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Request validation failed', [
                ['field' => 'google_id_token', 'message' => 'is required'],
            ]);
        }
        if (!in_array($clientType, ['web', 'native'], true)) {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Request validation failed', [
                ['field' => 'client_type', 'message' => 'must be web or native'],
            ]);
        }

        $googleIdentity = $this->googleTokens->verifyIdToken($googleIdToken);
        $googleAvatarUrl = UserProfileRules::normalizeAvatarUrl($googleIdentity['picture'] ?? null);

        $identity = $this->identities->findByProviderSubject('google', (string) $googleIdentity['subject']);
        if ($identity) {
            $userId = (int) ($identity['user_id'] ?? $identity['id']);
            $userLookup = $this->pdo->prepare('SELECT id, is_active FROM users WHERE id = :id LIMIT 1');
            $userLookup->execute([':id' => $userId]);
            $user = $userLookup->fetch();
            if (!$user || (int) $user['is_active'] !== 1) throw new HttpException(401, 'UNAUTHENTICATED', 'User must be invited before signing in');
            $this->identities->markGoogleUsed($userId, strtolower((string) $googleIdentity['email']), true);
            $this->syncGoogleAvatarUrl($userId, $googleAvatarUrl);
            $session = $this->sessions->create($userId, $clientType, $request);
            return $this->sessions->respond($userId, $session, $clientType);
        }

        if ($inviteToken === '') {
            throw new HttpException(401, 'UNAUTHENTICATED', 'User must be invited before signing in');
        }

        $invitation = $this->invitations->findActiveByToken($inviteToken);
        if (strtolower((string) $invitation['email']) !== strtolower((string) $googleIdentity['email'])) {
            throw new HttpException(409, 'CONFLICT', 'Google email does not match invite email');
        }

        $existingByEmail = $this->pdo->prepare('SELECT id FROM users WHERE email = :email LIMIT 1');
        $existingByEmail->execute([':email' => strtolower((string) $googleIdentity['email'])]);
        $row = $existingByEmail->fetch();
        if ($row) {
            if (!$this->methods->hasExternalProvider((int) $row['id'], 'google')) {
                throw new HttpException(409, 'CONFLICT', 'An account already exists for this email');
            }

            $this->syncGoogleAvatarUrl((int) $row['id'], $googleAvatarUrl);
            $this->invitations->markAccepted((int) $invitation['id'], (int) $row['id']);
            $this->audit->record(
                $request,
                (int) $row['id'],
                'session',
                'invitation.accepted',
                'invitation',
                (string) $invitation['invite_id'],
                [
                    'accepted_user_id' => (string) $row['id'],
                    'email' => strtolower((string) $googleIdentity['email']),
                    'role' => (string) $invitation['role'],
                    'auth_method' => 'google',
                    'existing_user' => true,
                ]
            );
            $session = $this->sessions->create((int) $row['id'], $clientType, $request);
            return $this->sessions->respond((int) $row['id'], $session, $clientType);
        }

        $this->pdo->beginTransaction();
        try {
            $insertUser = $this->pdo->prepare(
                'INSERT INTO users (email, display_name, avatar_url, email_verified, role, financial_privacy_state) VALUES (:email, :display_name, :avatar_url, 1, :role, \'vault_setup_required\')'
            );
            $insertUser->execute([
                ':email' => strtolower((string) $googleIdentity['email']),
                ':display_name' => (string) $invitation['invitee_name'],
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

    public function reauthenticate(Request $request): Response
    {
        $ctx = $this->auth->requireAuth($request);
        if ($ctx->authType !== 'session' || $ctx->sessionId === null) {
            throw new HttpException(401, 'UNAUTHENTICATED', 'An authenticated session is required');
        }

        $payload = $request->json();
        $method = (string) ($payload['method'] ?? '');
        $credential = $this->passwords->findForUser($ctx->userId());
        $identity = $this->identities->findForUserAndProvider($ctx->userId(), 'google');
        if (!in_array($method, ['password', 'google', 'passkey'], true) || ($method === 'password' && !$credential) || ($method === 'google' && !$identity) || ($method === 'passkey' && $this->passkeys === null)) {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Reauthentication method does not match the account');
        }

        if ($method === 'passkey') {
            // Challenge from POST /me/passkeys/reauth/options, bound to this session.
            $this->passkeys->verifyReauthentication($ctx, $payload);
        } elseif ($method === 'password') {
            $password = (string) ($payload['password'] ?? '');
            if ($password === '' || !password_verify($password, (string) $credential['password_hash'])) {
                throw new HttpException(401, 'UNAUTHENTICATED', 'Account verification failed');
            }
        } else {
            $googleIdToken = trim((string) ($payload['google_id_token'] ?? ''));
            $googleIdentity = $this->googleTokens->verifyIdToken($googleIdToken);
            if ((string) $identity['provider_subject'] !== $googleIdentity['subject']) {
                throw new HttpException(401, 'UNAUTHENTICATED', 'Google account verification failed');
            }
        }

        $this->pdo->beginTransaction();
        try {
            // Lock the live session row, then refresh it. Don't check the UPDATE's
            // rowCount: MySQL reports 0 affected rows when last_authenticated_at
            // already holds the current second (e.g. reauth right after sign-in).
            $sessionQuery = $this->pdo->prepare('SELECT session_id FROM user_sessions WHERE session_id = :session_id AND revoked_at IS NULL LIMIT 1 FOR UPDATE');
            $sessionQuery->execute([':session_id' => $ctx->sessionId]);
            if (!is_array($sessionQuery->fetch())) {
                throw new HttpException(401, 'UNAUTHENTICATED', 'Session is invalid or expired');
            }

            $refresh = $this->pdo->prepare('UPDATE user_sessions SET last_authenticated_at = UTC_TIMESTAMP() WHERE session_id = :session_id');
            $refresh->execute([':session_id' => $ctx->sessionId]);
            $this->audit->record(
                $request,
                $ctx->userId(),
                $ctx->authType,
                'session.reauthenticated',
                'session',
                $ctx->sessionId,
                ['method' => $method]
            );
            $this->pdo->commit();

            return Response::json(['status' => 'reauthenticated']);
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function refreshCsrf(Request $request): Response
    {
        $ctx = $this->auth->requireAuth($request);
        if ($ctx->authType !== 'session' || $ctx->sessionSource !== 'cookie' || $ctx->sessionId === null) {
            throw new HttpException(401, 'UNAUTHENTICATED', 'A cookie session is required');
        }

        $csrfToken = Str::randomHex(20);
        $stmt = $this->pdo->prepare('UPDATE user_sessions SET csrf_token_hash = :csrf_token_hash WHERE session_id = :session_id AND revoked_at IS NULL');
        $stmt->execute([
            ':csrf_token_hash' => Str::hashSha256($csrfToken),
            ':session_id' => $ctx->sessionId,
        ]);

        return Response::json(['csrf_token' => $csrfToken]);
    }

    public function signOut(Request $request): Response
    {
        $ctx = $this->auth->requireAuth($request);

        if ($ctx->authType === 'session' && $ctx->sessionId !== null) {
            $stmt = $this->pdo->prepare('UPDATE user_sessions SET revoked_at = UTC_TIMESTAMP() WHERE session_id = :session_id');
            $stmt->execute([':session_id' => $ctx->sessionId]);
        }

        $response = Response::noContent();
        if ($ctx->authType === 'session') {
            $response = $response->withHeader('Set-Cookie', $this->sessions->clearCookieHeader());
        }

        return $response;
    }

    private function syncGoogleAvatarUrl(int $userId, ?string $avatarUrl): void
    {
        $stmt = $this->pdo->prepare('UPDATE users SET avatar_url = :avatar_url WHERE id = :id');
        $stmt->execute([
            ':avatar_url' => $avatarUrl,
            ':id' => $userId,
        ]);
    }
}
