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

    /** @return array{session_id:string,expires_at:string,token:string,csrf_token:string} */
    public function create(int $userId, string $clientType, Request $request, ?string $existingDeviceId = null): array
    {
        $sessionId = Str::randomId('ses');
        $secret = Str::randomHex(20);
        $sessionToken = $sessionId . '.' . $secret;
        $sessionSecretHash = Str::hashSha256($secret);
        $csrfToken = Str::randomHex(20);
        $csrfTokenHash = Str::hashSha256($csrfToken);
        $ttlHours = $this->config->getInt('SESSION_TTL_HOURS', 168);
        $expiresAt = gmdate('Y-m-d H:i:s', time() + ($ttlHours * 3600));

        $hasDeviceId = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite' || array_filter($this->pdo->query('PRAGMA table_info(user_sessions)')->fetchAll(), static fn (array $column): bool => (string) ($column['name'] ?? '') === 'device_id') !== [];
        $stmt = $this->pdo->prepare($hasDeviceId
            ? 'INSERT INTO user_sessions (session_id, user_id, device_id, session_secret_hash, csrf_token_hash, client_type, ip_address, user_agent, last_seen_at, last_authenticated_at, expires_at) VALUES (:session_id, :user_id, :device_id, :session_secret_hash, :csrf_token_hash, :client_type, :ip_address, :user_agent, UTC_TIMESTAMP(), UTC_TIMESTAMP(), :expires_at)'
            : 'INSERT INTO user_sessions (session_id, user_id, session_secret_hash, csrf_token_hash, client_type, ip_address, user_agent, last_seen_at, last_authenticated_at, expires_at) VALUES (:session_id, :user_id, :session_secret_hash, :csrf_token_hash, :client_type, :ip_address, :user_agent, UTC_TIMESTAMP(), UTC_TIMESTAMP(), :expires_at)'
        );

        $parameters = [
            ':session_id' => $sessionId,
            ':user_id' => $userId,
            ':session_secret_hash' => $sessionSecretHash,
            ':csrf_token_hash' => $csrfTokenHash,
            ':client_type' => $clientType,
            ':ip_address' => $this->sessionIpAddress($request),
            ':user_agent' => substr((string) ($request->header('User-Agent') ?? ''), 0, 255),
            ':expires_at' => $expiresAt,
        ];
        if ($hasDeviceId) $parameters[':device_id'] = $existingDeviceId !== null && $existingDeviceId !== '' ? $existingDeviceId : $this->deviceId($request);
        $stmt->execute($parameters);

        $lookup = $this->pdo->prepare('SELECT expires_at FROM user_sessions WHERE session_id = :session_id LIMIT 1');
        $lookup->execute([':session_id' => $sessionId]);
        $row = $lookup->fetch();

        return [
            'session_id' => $sessionId,
            'expires_at' => (string) ($row['expires_at'] ?? ''),
            'token' => $sessionToken,
            'csrf_token' => $csrfToken,
        ];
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

        $response = Response::json($body, $statusCode);

        if ($clientType === 'native') {
            $body['session']['session_token'] = $session['token'];
            return Response::json($body, $statusCode);
        }

        $cookie = sprintf(
            'sid=%s; %s; Max-Age=%d',
            $session['token'],
            $this->sessionCookieAttributes(),
            $this->config->getInt('SESSION_TTL_HOURS', 168) * 3600
        );
        return $response->withHeader('Set-Cookie', $cookie);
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
