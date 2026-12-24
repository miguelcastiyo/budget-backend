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
use App\Auth\SessionTransaction;
use App\Http\HttpException;
use App\Http\Request;
use App\Http\Response;
use App\Security\AuditLogger;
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

        $this->sessions->requireWebOrigin($request, $clientType);
        $stmt = $this->pdo->prepare('SELECT id FROM users WHERE email = :email AND is_active = 1 LIMIT 1');
        $stmt->execute([':email' => $email]);
        $user = $stmt->fetch();
        if (!$user) {
            throw new HttpException(401, 'UNAUTHENTICATED', 'Invalid email or password');
        }

        $userId = (int) $user['id'];
        $credential = $this->passwords->findForUser($userId);
        if (!$credential || !password_verify($password, (string) $credential['password_hash'])) {
            throw new HttpException(401, 'UNAUTHENTICATED', 'Invalid email or password');
        }

        // Match password reset's account-first lock order. Recheck the exact
        // hash already verified so password verification runs outside the lock.
        $this->pdo->beginTransaction();
        try {
            $account = $this->pdo->prepare('SELECT (is_active = 1 AND email = :email) FROM users WHERE id = :id FOR UPDATE');
            $account->execute([':id' => $userId, ':email' => $email]);
            if ((int) $account->fetchColumn() !== 1) {
                throw new HttpException(401, 'UNAUTHENTICATED', 'Invalid email or password');
            }

            $current = $this->passwords->findForUser($userId, forUpdate: true);
            if (!$current || !hash_equals((string) $current['password_hash'], (string) $credential['password_hash'])) {
                throw new HttpException(401, 'UNAUTHENTICATED', 'Invalid email or password');
            }

            $this->passwords->markUsed($userId);
            $session = $this->sessions->create($userId, $clientType, $request);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return $this->sessions->respond($userId, $session, $clientType);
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

        $this->sessions->requireWebOrigin($request, $clientType);
        $googleIdentity = $this->googleTokens->verifyIdToken($googleIdToken);
        $googleAvatarUrl = UserProfileRules::normalizeAvatarUrl($googleIdentity['picture'] ?? null);

        $identity = $this->identities->findByProviderSubject('google', (string) $googleIdentity['subject']);
        if ($identity) {
            $userId = (int) ($identity['user_id'] ?? $identity['id']);
            $transaction = new SessionTransaction($this->pdo);
            $session = $transaction->run(function () use ($transaction, $identity, $userId, $googleIdentity, $googleAvatarUrl, $clientType, $payload, $request): array {
                $transaction->lockAccount($userId);
                $this->requireSameGoogleIdentity($userId, $identity);
                $authTime = $this->sessions->googleChallenges()->authenticate($googleIdentity, $payload['challenge_id'] ?? null);
                $this->identities->markGoogleUsed($userId, $googleIdentity['email'], true);
                $this->syncGoogleAvatarUrl($userId, $googleAvatarUrl);
                return $this->sessions->create($userId, $clientType, $request, $authTime, interactive: $authTime !== null);
            });
            return $this->sessions->respond($userId, $session, $clientType);
        }

        if ($inviteToken === '') {
            throw new HttpException(401, 'UNAUTHENTICATED', 'User must be invited before signing in');
        }

        $email = strtolower((string) $googleIdentity['email']);
        $this->pdo->beginTransaction();
        try {
            $invitation = $this->invitations->findActiveByToken($inviteToken, forUpdate: true);
            if (strtolower((string) $invitation['email']) !== $email) {
                throw new HttpException(409, 'CONFLICT', 'Google email does not match invite email');
            }

            // An existing account must sign in and link Google from settings.
            $existingByEmail = $this->pdo->prepare('SELECT id FROM users WHERE email = :email LIMIT 1');
            $existingByEmail->execute([':email' => $email]);
            if ($existingByEmail->fetch()) {
                throw new HttpException(409, 'CONFLICT', 'An account already exists for this email');
            }

            $insertUser = $this->pdo->prepare(
                'INSERT INTO users (email, display_name, avatar_url, email_verified, role, financial_privacy_state) VALUES (:email, :display_name, :avatar_url, 1, :role, \'vault_setup_required\')'
            );
            $insertUser->execute([
                ':email' => $email,
                ':display_name' => (string) $invitation['invitee_name'],
                ':avatar_url' => $googleAvatarUrl,
                ':role' => (string) $invitation['role'],
            ]);

            $userId = (int) $this->pdo->lastInsertId();
            $this->identities->createGoogle($userId, (string) $googleIdentity['subject'], $email, true);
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
                    'auth_method' => 'google',
                ]
            );
            $authTime = $this->sessions->googleChallenges()->authenticate($googleIdentity, $payload['challenge_id'] ?? null);
            $session = $this->sessions->create($userId, $clientType, $request, $authTime, interactive: $authTime !== null);

            $this->pdo->commit();

            return $this->sessions->respond($userId, $session, $clientType, 201);
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function googleOptions(Request $request): Response
    {
        $clientType = $request->json()['client_type'] ?? 'web';
        if (!in_array($clientType, ['web', 'native'], true)) {
            throw new HttpException(422, 'VALIDATION_ERROR', 'client_type must be web or native');
        }
        $this->sessions->requireWebOrigin($request, $clientType);
        return Response::json($this->sessions->googleChallenges()->create(null))->withHeader('Cache-Control', 'no-store');
    }

    public function googleReauthOptions(Request $request): Response
    {
        $auth = $this->auth->requireAuth($request);
        if (!$this->identities->findForUserAndProvider($auth->userId(), 'google')) {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Google sign-in is unavailable for this account');
        }
        return Response::json($this->sessions->googleChallenges()->create($auth->sessionId))->withHeader('Cache-Control', 'no-store');
    }

    public function reauthenticate(Request $request): Response
    {
        $ctx = $this->auth->requireAuth($request);
        $payload = $request->json();
        $method = (string) ($payload['method'] ?? '');
        $credential = null;
        $identity = null;
        $google = null;
        $assertion = null;

        switch ($method) {
            case 'passkey':
                if ($this->passkeys === null) {
                    throw new HttpException(422, 'VALIDATION_ERROR', 'Passkey sign-in is unavailable');
                }
                $assertion = $this->passkeys->prepareReauthentication($ctx, $payload);
                break;
            case 'password':
                $credential = $this->passwords->findForUser($ctx->userId());
                if (!$credential) {
                    throw new HttpException(422, 'VALIDATION_ERROR', 'Reauthentication method does not match the account');
                }
                if (!password_verify((string) ($payload['password'] ?? ''), (string) $credential['password_hash'])) {
                    throw new HttpException(401, 'REAUTH_VERIFICATION_FAILED', 'Account verification failed');
                }
                break;
            case 'google':
                $identity = $this->identities->findForUserAndProvider($ctx->userId(), 'google');
                if (!$identity) {
                    throw new HttpException(422, 'VALIDATION_ERROR', 'Reauthentication method does not match the account');
                }
                try {
                    $google = $this->googleTokens->verifyIdToken(trim((string) ($payload['google_id_token'] ?? '')));
                } catch (HttpException $error) {
                    if ($error->status === 401) {
                        throw new HttpException(401, 'REAUTH_VERIFICATION_FAILED', 'Google account verification failed');
                    }
                    throw $error;
                }
                if ((string) $identity['provider_subject'] !== $google['subject']) {
                    throw new HttpException(401, 'REAUTH_VERIFICATION_FAILED', 'Google account verification failed');
                }
                break;
            default:
                throw new HttpException(422, 'VALIDATION_ERROR', 'Reauthentication method does not match the account');
        }

        $transaction = new SessionTransaction($this->pdo);
        $proof = $transaction->run(function () use ($transaction, $ctx, $method, $payload, $credential, $identity, $google, $assertion, $request): ?array {
            $transaction->lockAccount($ctx->userId());
            $session = $transaction->lockSession($ctx);
            $authTime = time();

            if ($credential !== null) {
                $current = $this->passwords->findForUser($ctx->userId(), forUpdate: true);
                if (!$current || !hash_equals((string) $current['password_hash'], (string) $credential['password_hash'])) {
                    throw new HttpException(401, 'REAUTH_VERIFICATION_FAILED', 'Account verification failed');
                }
            } elseif ($identity !== null) {
                $this->requireSameGoogleIdentity($ctx->userId(), $identity);
                $authTime = $this->sessions->googleChallenges()->authenticate($google, $payload['challenge_id'] ?? null, $ctx->sessionId);
            } else {
                $this->passkeys->verifyReauthentication($ctx, $assertion);
            }

            if ($authTime === null) {
                // Compatibility during the client rollout. Legacy confirmation issues no proof.
                $stamp = $this->pdo->prepare('UPDATE user_sessions SET last_authenticated_at = UTC_TIMESTAMP() WHERE session_id = :id');
                $stamp->execute([':id' => $ctx->sessionId]);
                $proof = null;
            } else {
                $proof = $this->sessions->grantRecentAuth($ctx->sessionId, $session['session_expires_at'], $authTime);
                if ($proof === null) {
                    throw new HttpException(403, 'RECENT_AUTH_REQUIRED', 'Recent interactive authentication is required');
                }
            }
            $this->audit->record(
                $request,
                $ctx->userId(),
                $ctx->authType,
                'session.reauthenticated',
                'session',
                $ctx->sessionId,
                ['method' => $method]
            );
            return $proof;
        });

        return $this->sessions->respondReauthenticated($proof, (string) $ctx->sessionSource);
    }

    public function refreshCsrf(Request $request): Response
    {
        $ctx = $this->auth->requireAuth($request, touch: false);
        if ($ctx->sessionSource !== 'cookie' || $ctx->csrfToken === null) {
            throw new HttpException(401, 'UNAUTHENTICATED', 'A cookie session is required');
        }
        return Response::json(['csrf_token' => $ctx->csrfToken])->withHeader('Cache-Control', 'no-store');
    }

    public function signOut(Request $request): Response
    {
        $ctx = $this->auth->requireAuth($request);

        if ($ctx->authType === 'session' && $ctx->sessionId !== null) {
            $stmt = $this->pdo->prepare('UPDATE user_sessions SET revoked_at = UTC_TIMESTAMP() WHERE session_id = :session_id AND revoked_at IS NULL');
            $stmt->execute([':session_id' => $ctx->sessionId]);
        }

        $response = Response::noContent();
        if ($ctx->sessionSource === 'cookie') {
            $response = $response->withCookie($this->sessions->clearCookieHeader())
                ->withCookie($this->sessions->recentAuthCookie(null))->withHeader('Cache-Control', 'no-store');
        }

        return $response;
    }

    private function requireSameGoogleIdentity(int $userId, array $verified): void
    {
        $current = $this->identities->findForUserAndProvider($userId, 'google', forUpdate: true);
        if (!$current || (int) $current['id'] !== (int) $verified['id']
            || $current['provider_subject'] !== $verified['provider_subject']) {
            throw new HttpException(401, 'REAUTH_VERIFICATION_FAILED', 'Google account verification failed');
        }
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
