<?php

declare(strict_types=1);

namespace App\Auth;

use App\Core\Config;
use App\Http\HttpException;
use App\Support\Str;
use PDO;

/**
 * Single-use, nonce-bound challenges for Google sign-in and Google reauthentication.
 *
 * Google recency is judged by the challenge, not by the token's auth_time claim.
 * Google sets auth_time to the user's last Google Account sign-in on the device,
 * often weeks ago, and offers no way to force a fresh one. A token that carries
 * this challenge's nonce was minted for this request (and, for reauth, this
 * session) within the challenge's lifetime, so verification time is the
 * authentication time.
 */
final class GoogleSessionChallenge
{
    public const TTL_SECONDS = 300;

    public function __construct(private readonly PDO $pdo, private readonly Config $config)
    {
    }

    public function create(?string $sessionId): array
    {
        $id = Str::randomId('gsc');
        $nonce = Str::randomHex(32);
        $expiresAt = gmdate('Y-m-d H:i:s', time() + self::TTL_SECONDS);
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

        $expiry = $this->pdo->prepare('SELECT expires_at FROM google_session_challenges WHERE challenge_id = :id');
        $expiry->execute([':id' => $id]);
        $stored = $expiry->fetchColumn();
        $expiresAt = is_string($stored) ? strtotime($stored . ' UTC') : false;
        $issuedAt = $identity['issued_at'] ?? null;
        $now = time();
        $skew = max(0, $this->config->getInt('GOOGLE_ID_TOKEN_CLOCK_SKEW_SECONDS', 300));
        // The nonce already proves the token postdates the challenge; iat is a consistency check.
        if ($expiresAt === false || !is_int($issuedAt)
            || $issuedAt < $expiresAt - self::TTL_SECONDS - $skew || $issuedAt > $now + $skew) {
            if ($sessionId !== null) {
                throw new HttpException(403, 'GOOGLE_REAUTH_REQUIRED', 'Start a new Google confirmation');
            }
            return null;
        }
        return $now;
    }
}
