<?php

declare(strict_types=1);

namespace App\Auth;

use App\Core\Config;
use App\Http\HttpException;
use App\Support\Str;
use PDO;

final class GoogleSessionChallenge
{
    public function __construct(private readonly PDO $pdo, private readonly Config $config)
    {
    }

    public function create(?string $sessionId): array
    {
        $id = Str::randomId('gsc');
        $nonce = Str::randomHex(32);
        $expiresAt = gmdate('Y-m-d H:i:s', time() + 300);
        $insert = $this->pdo->prepare(
            'INSERT INTO google_session_challenges (challenge_id, nonce_hash, session_id, expires_at)
             VALUES (:id, :nonce, :session_id, :expires_at)'
        );
        $insert->execute([':id' => $id, ':nonce' => Str::hashSha256($nonce), ':session_id' => $sessionId, ':expires_at' => $expiresAt]);
        return ['challenge_id' => $id, 'nonce' => $nonce, 'expires_at' => str_replace(' ', 'T', $expiresAt) . 'Z'];
    }

    /** Consume a verified token's challenge inside the transaction that issues the session or proof. */
    public function authenticate(array $identity, mixed $id, ?string $sessionId = null): ?int
    {
        if ($id === null && ($sessionId === null || !$this->config->getBool('SESSION_HARDENING_ENFORCED', true))) {
            return null;
        }
        $nonce = $identity['nonce'] ?? null;
        if (!is_string($id) || preg_match('/^gsc_[a-f0-9]{20}$/D', $id) !== 1 || !is_string($nonce)) {
            throw new HttpException(403, 'GOOGLE_REAUTH_REQUIRED', 'Start a new Google confirmation');
        }

        $scope = $sessionId === null ? 'session_id IS NULL' : 'session_id = :session_id';
        $update = $this->pdo->prepare(
            'UPDATE google_session_challenges SET consumed_at = UTC_TIMESTAMP() WHERE challenge_id = :id
             AND nonce_hash = :nonce AND expires_at > UTC_TIMESTAMP() AND consumed_at IS NULL AND ' . $scope
        );
        $params = [':id' => $id, ':nonce' => Str::hashSha256($nonce)];
        if ($sessionId !== null) {
            $params[':session_id'] = $sessionId;
        }
        $update->execute($params);
        if ($update->rowCount() !== 1) {
            throw new HttpException(403, 'GOOGLE_REAUTH_REQUIRED', 'Start a new Google confirmation');
        }

        $authenticatedAt = $identity['auth_time'] ?? null;
        $issuedAt = $identity['issued_at'] ?? null;
        $now = time();
        $window = max(1, $this->config->getInt('RECENT_AUTH_WINDOW_SECONDS', 900));
        if (!is_int($authenticatedAt) || !is_int($issuedAt) || $authenticatedAt > $issuedAt
            || $authenticatedAt > $now || $authenticatedAt <= $now - $window) {
            if ($sessionId !== null) {
                throw new HttpException(403, 'GOOGLE_REAUTH_REQUIRED', 'Sign in to your Google Account again, then retry here, or use a Budget password or passkey');
            }
            return null;
        }
        return $authenticatedAt;
    }
}
