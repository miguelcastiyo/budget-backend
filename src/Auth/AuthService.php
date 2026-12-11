<?php

declare(strict_types=1);

namespace App\Auth;

use App\Core\Config;
use App\Http\HttpException;
use App\Http\Request;
use App\Support\Str;
use PDO;

final class AuthService
{
    /** @var array{token:string,max_age:int}|null */
    private ?array $cookieRenewal = null;

    public function __construct(
        private readonly PDO $pdo,
        private readonly Config $config
    )
    {
    }

    public function requireAuth(Request $request): AuthContext
    {
        $authHeader = (string) ($request->header('Authorization') ?? '');

        if (str_starts_with($authHeader, 'Session ')) {
            $token = trim(substr($authHeader, 8));
            return $this->authenticateSessionToken($token, $request, 'header');
        }

        $cookieToken = (string) ($request->cookies['sid'] ?? '');
        if ($cookieToken !== '') {
            return $this->authenticateSessionToken($cookieToken, $request, 'cookie');
        }

        throw new HttpException(401, 'UNAUTHENTICATED', 'Authentication required');
    }

    public function requireRole(AuthContext $auth, array $roles): void
    {
        if (!in_array($auth->role(), $roles, true)) {
            throw new HttpException(403, 'FORBIDDEN', 'Insufficient role');
        }
    }

    private function authenticateSessionToken(string $token, Request $request, string $source): AuthContext
    {
        $parts = explode('.', $token, 2);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            throw new HttpException(401, 'UNAUTHENTICATED', 'Invalid session token format');
        }

        [$sessionId, $sessionSecret] = $parts;
        $sessionSecretHash = Str::hashSha256($sessionSecret);

        $sql = <<<SQL
SELECT
  us.session_id,
  us.device_id AS device_id,
  us.csrf_token_hash,
  us.last_seen_at,
  us.last_authenticated_at AS session_last_authenticated_at,
  us.created_at AS session_created_at,
  us.expires_at AS session_expires_at,
  u.id,
  u.email,
  u.display_name,
  u.avatar_url,
  u.user_preferences,
  u.email_verified,
  u.role,
  u.created_at
FROM user_sessions us
JOIN users u ON u.id = us.user_id
WHERE us.session_id = :session_id
  AND us.session_secret_hash = :session_secret_hash
  AND us.revoked_at IS NULL
  AND us.expires_at > CURRENT_TIMESTAMP
  AND u.is_active = 1
LIMIT 1
SQL;

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            ':session_id' => $sessionId,
            ':session_secret_hash' => $sessionSecretHash,
        ]);

        $row = $stmt->fetch();
        if (!$row) {
            throw new HttpException(401, 'UNAUTHENTICATED', 'Session is invalid or expired');
        }

        if ($source === 'cookie' && $this->isCsrfProtectedMethod($request->method)) {
            $providedCsrfToken = trim((string) ($request->header('X-CSRF-Token') ?? ''));
            if ($providedCsrfToken === '') {
                throw new HttpException(403, 'FORBIDDEN', 'Missing CSRF token');
            }

            $csrfTokenHash = (string) ($row['csrf_token_hash'] ?? '');
            if ($csrfTokenHash === '' || !hash_equals($csrfTokenHash, Str::hashSha256($providedCsrfToken))) {
                throw new HttpException(403, 'FORBIDDEN', 'Invalid CSRF token');
            }
        }

        if ($this->shouldTouchSession($row['last_seen_at'] ?? null)) {
            $renewedExpiry = $this->renewedExpiry($row['session_expires_at'] ?? null, $row['session_created_at'] ?? null);
            if ($renewedExpiry === null) {
                $touch = $this->pdo->prepare('UPDATE user_sessions SET last_seen_at = CURRENT_TIMESTAMP WHERE session_id = :session_id');
                $touch->execute([':session_id' => $sessionId]);
            } else {
                $touch = $this->pdo->prepare('UPDATE user_sessions SET last_seen_at = CURRENT_TIMESTAMP, expires_at = :expires_at WHERE session_id = :session_id AND revoked_at IS NULL');
                $touch->execute([':expires_at' => gmdate('Y-m-d H:i:s', $renewedExpiry), ':session_id' => $sessionId]);
                if ($source === 'cookie' && $touch->rowCount() === 1) {
                    $this->cookieRenewal = ['token' => $token, 'max_age' => max(0, $renewedExpiry - time())];
                }
            }
        }

        return new AuthContext(
            $row,
            'session',
            $sessionId,
            $source,
            (string) ($row['device_id'] ?? '')
        );
    }

    /**
     * The session cookie to re-send because this request extended a
     * cookie-authenticated session, or null. Clears the pending renewal.
     *
     * @return array{token:string,max_age:int}|null
     */
    public function takeCookieRenewal(): ?array
    {
        $renewal = $this->cookieRenewal;
        $this->cookieRenewal = null;
        return $renewal;
    }

    /**
     * Sliding expiry: an active session is extended to SESSION_TTL_HOURS from
     * now, but never past SESSION_MAX_AGE_DAYS after it was created and never
     * shortened. Returns the new expiry as a Unix timestamp, or null when the
     * expiry does not change. SESSION_MAX_AGE_DAYS=0 disables extension.
     */
    private function renewedExpiry(mixed $expiresAt, mixed $createdAt): ?int
    {
        $maxAgeDays = $this->config->getInt('SESSION_MAX_AGE_DAYS', 90);
        $ttlHours = $this->config->getInt('SESSION_TTL_HOURS', 168);
        if ($maxAgeDays <= 0 || $ttlHours <= 0 || !is_string($expiresAt) || !is_string($createdAt)) {
            return null;
        }

        $currentExpiry = strtotime($expiresAt . ' UTC');
        $created = strtotime($createdAt . ' UTC');
        if ($currentExpiry === false || $created === false) {
            return null;
        }

        $candidate = min(time() + ($ttlHours * 3600), $created + ($maxAgeDays * 86400));
        return $candidate > $currentExpiry ? $candidate : null;
    }

    private function isCsrfProtectedMethod(string $method): bool
    {
        $method = strtoupper($method);
        return !in_array($method, ['GET', 'HEAD', 'OPTIONS'], true);
    }

    private function shouldTouchSession(mixed $lastSeenAt): bool
    {
        if (!is_string($lastSeenAt) || trim($lastSeenAt) === '') {
            return true;
        }

        $lastSeenUnix = strtotime($lastSeenAt . ' UTC');
        if ($lastSeenUnix === false) {
            return true;
        }

        $intervalSeconds = max(0, $this->config->getInt('SESSION_LAST_SEEN_UPDATE_INTERVAL_SECONDS', 300));
        if ($intervalSeconds === 0) {
            return true;
        }

        return $lastSeenUnix <= (time() - $intervalSeconds);
    }
}
