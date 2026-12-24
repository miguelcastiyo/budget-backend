<?php

declare(strict_types=1);

namespace App\Auth;

use App\Core\Config;
use App\Http\HttpException;
use App\Http\Request;
use App\Http\RequestOrigin;
use App\Http\Response;
use App\Support\Str;
use App\Support\UserProfileRules;
use PDO;

/**
 * Issues sessions for sign-in, invitation acceptance and Google sign-up, and
 * builds the shared auth response (session cookie for web, token for native).
 *
 * create() and respond() are separate on purpose: some callers create the
 * session inside a transaction and only build the response after commit.
 */
final class SessionIssuer
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly Config $config
    ) {
    }

    /** @return array{session_id:string,expires_at:string,token:string,csrf_token:string,recent_auth:array{token:string,deadline:int}|null} */
    public function create(int $userId, string $clientType, Request $request, ?int $authenticatedAt = null, bool $interactive = true): array
    {
        $sessionId = Str::randomId('ses');
        $secret = Str::randomHex(20);
        $sessionToken = $sessionId . '.' . $secret;
        $sessionSecretHash = Str::hashSha256($secret);
        $csrfToken = self::csrfToken($sessionId, $secret);
        $csrfTokenHash = Str::hashSha256($csrfToken);
        $ttlHours = $this->config->getInt('SESSION_TTL_HOURS', 168);
        $now = time();
        $maxAge = $this->config->getInt('SESSION_MAX_AGE_DAYS', 90);
        $ttl = $ttlHours * 3600;
        $expiresAt = gmdate('Y-m-d H:i:s', $now + ($maxAge > 0 ? min($ttl, $maxAge * 86400) : $ttl));
        $authenticatedAt = $interactive ? ($authenticatedAt ?? $now) : null;
        $lastAuthenticatedAt = $authenticatedAt;
        if ($lastAuthenticatedAt === null && !$this->config->getBool('SESSION_HARDENING_ENFORCED', true)) {
            $lastAuthenticatedAt = $now;
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO user_sessions (session_id, user_id, device_id, session_secret_hash, csrf_token_hash, client_type, ip_address, user_agent, last_seen_at, last_authenticated_at, expires_at) VALUES (:session_id, :user_id, :device_id, :session_secret_hash, :csrf_token_hash, :client_type, :ip_address, :user_agent, UTC_TIMESTAMP(), :authenticated_at, :expires_at)'
        );

        $stmt->execute([
            ':session_id' => $sessionId,
            ':user_id' => $userId,
            ':device_id' => $this->deviceId($request),
            ':session_secret_hash' => $sessionSecretHash,
            ':csrf_token_hash' => $csrfTokenHash,
            ':client_type' => $clientType,
            ':ip_address' => $this->sessionIpAddress($request),
            ':user_agent' => $request->userAgentForStorage(),
            ':authenticated_at' => $lastAuthenticatedAt === null ? null : gmdate('Y-m-d H:i:s', $lastAuthenticatedAt),
            ':expires_at' => $expiresAt,
        ]);

        return [
            'session_id' => $sessionId,
            'expires_at' => $expiresAt,
            'token' => $sessionToken,
            'csrf_token' => $csrfToken,
            'recent_auth' => $authenticatedAt === null ? null : $this->grantRecentAuth($sessionId, $expiresAt, $authenticatedAt),
        ];
    }

    public function googleChallenges(): GoogleSessionChallenge
    {
        return new GoogleSessionChallenge($this->pdo, $this->config);
    }

    public static function csrfToken(string $sessionId, string $secret): string
    {
        return hash_hmac('sha256', 'budget/session-csrf/v1/' . $sessionId, $secret);
    }

    public function clientType(Request $request, mixed $value): string
    {
        $clientType = $value ?? 'web';
        if (!in_array($clientType, ['web', 'native'], true)) {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Request validation failed', [
                ['field' => 'client_type', 'message' => 'must be web or native'],
            ]);
        }
        $this->requireWebOrigin($request, $clientType);
        return $clientType;
    }

    public function requireWebOrigin(Request $request, string $clientType): void
    {
        if ($clientType !== 'web' || !$this->config->getBool('SESSION_HARDENING_ENFORCED', true)) {
            return;
        }

        $localOrigins = strtolower((string) $this->config->get('APP_ENV', 'local')) === 'local'
            ? 'http://localhost:3000,http://127.0.0.1:3000'
            : '';
        $allowed = array_map('trim', explode(',', (string) $this->config->get('SESSION_WEB_ALLOWED_ORIGINS', $localOrigins)));
        $origin = $request->header('Origin');
        $mediaType = strtolower(trim(explode(';', $request->header('Content-Type') ?? '', 2)[0]));
        if ($origin === null || $origin === '' || $origin === 'null' || !in_array($origin, $allowed, true)
            || $mediaType !== 'application/json') {
            throw new HttpException(403, 'FORBIDDEN', 'A trusted browser origin and JSON content type are required');
        }
    }

    public function grantRecentAuth(string $sessionId, string $expiry, int $authenticatedAt): ?array
    {
        $deadline = min(
            (int) strtotime($expiry . ' UTC'),
            $authenticatedAt + max(1, $this->config->getInt('RECENT_AUTH_WINDOW_SECONDS', 900))
        );
        if ($deadline <= time()) {
            return null;
        }

        $token = Str::randomHex(32);
        $stmt = $this->pdo->prepare(
            'UPDATE user_sessions SET recent_auth_token_hash = :hash, recent_auth_expires_at = :deadline,
             last_authenticated_at = :authenticated_at WHERE session_id = :session_id'
        );
        $stmt->execute([
            ':hash' => Str::hashSha256($token),
            ':deadline' => gmdate('Y-m-d H:i:s', $deadline),
            ':authenticated_at' => gmdate('Y-m-d H:i:s', $authenticatedAt),
            ':session_id' => $sessionId,
        ]);
        return ['token' => $token, 'deadline' => $deadline];
    }

    public function respond(int $userId, array $session, string $clientType, int $statusCode = 200): Response
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, email, display_name, role, avatar_url, user_preferences FROM users WHERE id = :id LIMIT 1'
        );
        $stmt->execute([':id' => $userId]);
        $user = $stmt->fetch();

        if (!$user) {
            throw new HttpException(500, 'INTERNAL_ERROR', 'User was not found after authentication');
        }

        $body = [
            'user' => [
                'id' => (string) $user['id'],
                'email' => (string) $user['email'],
                'display_name' => (string) $user['display_name'],
                'role' => (string) $user['role'],
                'avatar_url' => $user['avatar_url'] !== null ? (string) $user['avatar_url'] : null,
                'onboarding_complete' => UserProfileRules::isOnboardingComplete((string) $user['display_name']),
                'user_preferences' => UserProfileRules::normalizePreferences($user['user_preferences'] ?? null),
            ],
            'session' => [
                'session_id' => $session['session_id'],
                'expires_at' => $session['expires_at'],
                'csrf_token' => $session['csrf_token'],
            ],
        ];

        $proof = $session['recent_auth'] ?? null;
        if ($clientType === 'native') {
            $body['session']['session_token'] = $session['token'];
            if ($proof !== null) {
                $body['session']['recent_auth_token'] = $proof['token'];
            }
            return Response::json($body, $statusCode)->withHeader('Cache-Control', 'no-store');
        }

        return Response::json($body, $statusCode)
            ->withHeader('Cache-Control', 'no-store')
            ->withCookie($this->sessionCookieHeader($session['token'], max(0, (int) strtotime($session['expires_at'] . ' UTC') - time())))
            ->withCookie($this->recentAuthCookie($proof));
    }

    public function respondReauthenticated(?array $proof, string $source): Response
    {
        $body = ['status' => 'reauthenticated'];
        if ($source === 'header' && $proof !== null) {
            $body['recent_auth_token'] = $proof['token'];
        }
        $response = Response::json($body)->withHeader('Cache-Control', 'no-store');
        return $source === 'cookie' ? $response->withCookie($this->recentAuthCookie($proof)) : $response;
    }

    public function recentAuthCookie(?array $proof): string
    {
        return sprintf('sid_recent=%s; %s; Max-Age=%d', $proof['token'] ?? '', $this->sessionCookieAttributes(),
            $proof === null ? 0 : max(0, $proof['deadline'] - time()));
    }

    /** Set-Cookie value for the web session cookie; also used to re-send it when a session is extended. */
    public function sessionCookieHeader(string $token, int $maxAgeSeconds): string
    {
        return sprintf('sid=%s; %s; Max-Age=%d', $token, $this->sessionCookieAttributes(), $maxAgeSeconds);
    }

    public function clearCookieHeader(): string
    {
        return sprintf('sid=; %s; Max-Age=0', $this->sessionCookieAttributes());
    }

    private function deviceId(Request $request): string
    {
        $value = trim((string) ($request->header('X-Budget-Device-ID') ?? ''));
        if (preg_match('/^dev_[A-Za-z0-9_-]{10,64}$/', $value) === 1) return $value;
        return Str::randomId('dev');
    }

    private function sessionIpAddress(Request $request): ?string
    {
        $ip = (new RequestOrigin($this->config))->clientIp($request);
        return $ip === 'unknown' ? null : substr($ip, 0, 45);
    }

    private function sessionCookieAttributes(): string
    {
        $parts = ['Path=/', 'HttpOnly', 'SameSite=Lax'];
        if ($this->shouldUseSecureCookies()) {
            $parts[] = 'Secure';
        }

        return implode('; ', $parts);
    }

    private function shouldUseSecureCookies(): bool
    {
        $override = strtolower(trim((string) $this->config->get('SESSION_COOKIE_SECURE', '')));
        if (in_array($override, ['1', 'true', 'yes', 'on'], true)) {
            return true;
        }
        if (in_array($override, ['0', 'false', 'no', 'off'], true)) {
            return false;
        }

        return strtolower(trim((string) $this->config->get('APP_ENV', 'local'))) === 'production';
    }
}
