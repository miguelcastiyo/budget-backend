<?php

declare(strict_types=1);

namespace App\Auth;

use App\Http\HttpException;
use App\Http\Request;
use App\Http\Response;
use App\Security\AuditLogger;
use App\Support\UserProfileRules;
use PDO;
use PDOException;

final class InvitationAcceptance
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly InvitationRepository $invitations,
        private readonly PasswordCredentialRepository $passwords,
        private readonly AuthIdentityRepository $identities,
        private readonly AuditLogger $audit,
        private readonly SessionIssuer $sessions
    ) {}

    /** @param string|array<string,mixed> $credential Password or verified Google identity. */
    public function accept(Request $request, string $inviteToken, ?string $displayName, string $clientType, string|array $credential, mixed $challengeId = null): Response
    {
        [$userId, $session] = (new SessionTransaction($this->pdo))->run(function () use ($request, $inviteToken, $displayName, $clientType, $credential, $challengeId): array {
            $invitation = $this->invitations->findActiveByToken($inviteToken, forUpdate: true);
            $email = (string) $invitation['email'];
            $name = $displayName ?? (string) $invitation['invitee_name'];
            $avatarUrl = null;
            if (is_array($credential)) {
                $email = strtolower($credential['email']);
                if (strtolower((string) $invitation['email']) !== $email) {
                    throw new HttpException(409, 'CONFLICT', 'Google email does not match invite email');
                }
                if ($displayName === '') {
                    $name = $this->resolveGoogleDisplayName($credential['name'] ?? null, $email, (string) $invitation['invitee_name']);
                }
                $avatarUrl = UserProfileRules::normalizeAvatarUrl($credential['picture'] ?? null);
            }

            $insertUser = $this->pdo->prepare(
                "INSERT INTO users (email, display_name, avatar_url, email_verified, role, financial_privacy_state)
                 VALUES (:email, :display_name, :avatar_url, 1, :role, 'vault_setup_required')"
            );
            try {
                $insertUser->execute([':email' => $email, ':display_name' => $name, ':avatar_url' => $avatarUrl, ':role' => $invitation['role']]);
            } catch (PDOException $error) {
                // Different invitations can reach this insert for the same email.
                if ((int) ($error->errorInfo[1] ?? 0) === 1062) {
                    $message = $displayName === null ? 'An account already exists for this email' : 'User already exists for this invitation email';
                    throw new HttpException(409, 'CONFLICT', $message);
                }
                throw $error;
            }

            $userId = (int) $this->pdo->lastInsertId();
            if (is_array($credential)) {
                $this->identities->createGoogle($userId, (string) $credential['subject'], $email, true);
            } else {
                $this->passwords->create($userId, PasswordPolicy::hash($credential));
            }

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
                    'auth_method' => is_array($credential) ? 'google' : 'password',
                ]
            );
            $authTime = is_array($credential) ? $this->sessions->googleChallenges()->authenticate($credential, $challengeId) : null;
            $session = $this->sessions->create(
                $userId, $clientType, $request, $authTime, interactive: is_string($credential) || $authTime !== null
            );
            return [$userId, $session];
        });

        return $this->sessions->respond($userId, $session, $clientType, 201);
    }

    private function resolveGoogleDisplayName(?string $googleName, string $email, string $inviteeName = ''): string
    {
        $candidate = trim((string) ($googleName ?? ''));
        if ($candidate !== '') {
            return mb_substr($candidate, 0, UserProfileRules::DISPLAY_NAME_MAX_LENGTH, 'UTF-8');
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
