<?php

declare(strict_types=1);

namespace App\Privacy;

use PDO;

/**
 * Persistence for vault unlock grace keys: the server half of a split key.
 * The device keeps the vault key wrapped with grace_key; this table never sees
 * that wrapped copy. Validity is always decided here in SQL against
 * UTC_TIMESTAMP() so a client clock cannot extend it, and it requires the
 * owning session to still be live, which makes every session revocation path
 * (sign-out, device removal, password reset, account deletion, expiry) a grace
 * revocation as well.
 */
final class UnlockGraceRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** One grace key per session: a new unlock replaces the previous one. */
    public function replaceForSession(int $userId, string $sessionId, string $deviceId, string $graceId, string $graceKey): void
    {
        $ownTransaction = !$this->pdo->inTransaction();
        if ($ownTransaction) $this->pdo->beginTransaction();
        try {
            $this->deleteForSession($userId, $sessionId);
            $insert = $this->pdo->prepare(
                'INSERT INTO vault_unlock_grace_keys (grace_id, user_id, session_id, device_id, grace_key, created_at, last_active_at)
                 VALUES (:grace_id, :user_id, :session_id, :device_id, :grace_key, UTC_TIMESTAMP(), UTC_TIMESTAMP())'
            );
            $insert->bindValue(':grace_id', $graceId);
            $insert->bindValue(':user_id', $userId, PDO::PARAM_INT);
            $insert->bindValue(':session_id', $sessionId);
            $insert->bindValue(':device_id', $deviceId);
            $insert->bindValue(':grace_key', $graceKey, PDO::PARAM_LOB);
            $insert->execute();
            if ($ownTransaction) $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($ownTransaction && $this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    /**
     * The grace row if it belongs to this user and session, its session is live,
     * it was used within $idleSeconds and created within $maxAgeSeconds.
     *
     * @return array{grace_id:string,grace_key:string,expires_at:string}|null
     */
    public function findValid(int $userId, string $sessionId, string $graceId, int $idleSeconds, int $maxAgeSeconds): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT g.grace_id, g.grace_key,
                    LEAST(DATE_ADD(g.last_active_at, INTERVAL :idle_a SECOND), DATE_ADD(g.created_at, INTERVAL :max_a SECOND), s.expires_at) AS expires_at
             FROM vault_unlock_grace_keys g
             JOIN user_sessions s ON s.session_id = g.session_id AND s.user_id = g.user_id
             WHERE g.grace_id = :grace_id AND g.user_id = :user_id AND g.session_id = :session_id
               AND s.revoked_at IS NULL AND s.expires_at > UTC_TIMESTAMP()
               AND g.last_active_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL :idle_b SECOND)
               AND g.created_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL :max_b SECOND)
             LIMIT 1'
        );
        $stmt->bindValue(':grace_id', $graceId);
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':session_id', $sessionId);
        foreach ([':idle_a', ':idle_b'] as $name) $stmt->bindValue($name, $idleSeconds, PDO::PARAM_INT);
        foreach ([':max_a', ':max_b'] as $name) $stmt->bindValue($name, $maxAgeSeconds, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch();
        if (!is_array($row)) return null;
        return ['grace_id' => (string) $row['grace_id'], 'grace_key' => (string) $row['grace_key'], 'expires_at' => (string) $row['expires_at']];
    }

    public function touch(string $graceId): void
    {
        $stmt = $this->pdo->prepare('UPDATE vault_unlock_grace_keys SET last_active_at = UTC_TIMESTAMP() WHERE grace_id = :grace_id');
        $stmt->execute([':grace_id' => $graceId]);
    }

    public function deleteById(int $userId, string $sessionId, string $graceId): int
    {
        $stmt = $this->pdo->prepare('DELETE FROM vault_unlock_grace_keys WHERE user_id = :user_id AND session_id = :session_id AND grace_id = :grace_id');
        $stmt->execute([':user_id' => $userId, ':session_id' => $sessionId, ':grace_id' => $graceId]);
        return $stmt->rowCount();
    }

    public function deleteForSession(int $userId, string $sessionId): int
    {
        $stmt = $this->pdo->prepare('DELETE FROM vault_unlock_grace_keys WHERE user_id = :user_id AND session_id = :session_id');
        $stmt->execute([':user_id' => $userId, ':session_id' => $sessionId]);
        return $stmt->rowCount();
    }

    public function deleteForUser(int $userId): int
    {
        $stmt = $this->pdo->prepare('DELETE FROM vault_unlock_grace_keys WHERE user_id = :user_id');
        $stmt->execute([':user_id' => $userId]);
        return $stmt->rowCount();
    }

    public function deleteForDevice(int $userId, string $deviceId): int
    {
        $stmt = $this->pdo->prepare('DELETE FROM vault_unlock_grace_keys WHERE user_id = :user_id AND device_id = :device_id');
        $stmt->execute([':user_id' => $userId, ':device_id' => $deviceId]);
        return $stmt->rowCount();
    }

    /** Removes this user's grace rows that can no longer be redeemed. */
    public function purgeExpiredForUser(int $userId, int $idleSeconds, int $maxAgeSeconds): int
    {
        $stmt = $this->pdo->prepare(
            'DELETE g FROM vault_unlock_grace_keys g
             LEFT JOIN user_sessions s ON s.session_id = g.session_id
             WHERE g.user_id = :user_id
               AND (s.session_id IS NULL OR s.revoked_at IS NOT NULL OR s.expires_at <= UTC_TIMESTAMP()
                    OR g.last_active_at <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL :idle SECOND)
                    OR g.created_at <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL :max SECOND))'
        );
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':idle', $idleSeconds, PDO::PARAM_INT);
        $stmt->bindValue(':max', $maxAgeSeconds, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->rowCount();
    }
}
