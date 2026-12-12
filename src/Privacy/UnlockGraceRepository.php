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
    private const VALIDITY_SQL = '
        s.revoked_at IS NULL AND s.expires_at > UTC_TIMESTAMP()
        AND g.last_active_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL :idle SECOND)
        AND g.created_at > DATE_SUB(UTC_TIMESTAMP(), INTERVAL :max_age SECOND)';

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** One grace key per session: a new unlock replaces the previous one. */
    public function replaceForSession(int $userId, string $sessionId, string $deviceId, string $graceId, string $graceKey): bool
    {
        return $this->transaction(function () use ($userId, $sessionId, $deviceId, $graceId, $graceKey): bool {
            if (!$this->lockLiveSession($userId, $sessionId)) {
                return false;
            }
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
            return true;
        });
    }

    /**
     * The grace row if it belongs to this user and session, its session is live,
     * it was used within $idleSeconds and created within $maxAgeSeconds.
     *
     * @return array{grace_id:string,grace_key:string,expires_at:string}|null
     */
    public function findValid(int $userId, string $sessionId, string $graceId, int $idleSeconds, int $maxAgeSeconds, bool $forUpdate = false): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT g.grace_id, g.grace_key,
                    LEAST(DATE_ADD(g.last_active_at, INTERVAL :idle_a SECOND), DATE_ADD(g.created_at, INTERVAL :max_a SECOND), s.expires_at) AS expires_at
             FROM vault_unlock_grace_keys g
             JOIN user_sessions s ON s.session_id = g.session_id AND s.user_id = g.user_id
             WHERE g.grace_id = :grace_id AND g.user_id = :user_id AND g.session_id = :session_id AND '
             . self::VALIDITY_SQL . ' LIMIT 1' . ($forUpdate ? ' FOR UPDATE' : '')
        );
        $stmt->bindValue(':grace_id', $graceId);
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':session_id', $sessionId);
        $stmt->bindValue(':idle_a', $idleSeconds, PDO::PARAM_INT);
        $stmt->bindValue(':max_a', $maxAgeSeconds, PDO::PARAM_INT);
        $stmt->bindValue(':idle', $idleSeconds, PDO::PARAM_INT);
        $stmt->bindValue(':max_age', $maxAgeSeconds, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch();
        if (!is_array($row)) return null;
        return ['grace_id' => (string) $row['grace_id'], 'grace_key' => (string) $row['grace_key'], 'expires_at' => (string) $row['expires_at']];
    }

    /** @return array{grace_id:string,grace_key:string,expires_at:string}|null */
    public function refresh(int $userId, string $sessionId, string $graceId, int $idleSeconds, int $maxAgeSeconds): ?array
    {
        return $this->transaction(function () use ($userId, $sessionId, $graceId, $idleSeconds, $maxAgeSeconds): ?array {
            if (!$this->lockLiveSession($userId, $sessionId)) {
                $this->deleteById($userId, $sessionId, $graceId);
                return null;
            }

            $lock = $this->pdo->prepare(
                'SELECT id FROM vault_unlock_grace_keys
                 WHERE grace_id = :grace_id AND user_id = :user_id AND session_id = :session_id FOR UPDATE'
            );
            $lock->execute([':grace_id' => $graceId, ':user_id' => $userId, ':session_id' => $sessionId]);
            $id = $lock->fetchColumn();
            if ($id === false) {
                return null;
            }

            // Evaluate expiry after both locks are held. A grace can expire while waiting for either lock.
            $touch = $this->pdo->prepare(
                'UPDATE vault_unlock_grace_keys g
                 JOIN user_sessions s ON s.session_id = g.session_id AND s.user_id = g.user_id
                 SET g.last_active_at = UTC_TIMESTAMP() WHERE g.id = :id AND ' . self::VALIDITY_SQL
            );
            $touch->bindValue(':id', (int) $id, PDO::PARAM_INT);
            $touch->bindValue(':idle', $idleSeconds, PDO::PARAM_INT);
            $touch->bindValue(':max_age', $maxAgeSeconds, PDO::PARAM_INT);
            $touch->execute();

            // A same-second refresh may report zero changed rows. Only the current read can authorize returning the key.
            $grace = $this->findValid($userId, $sessionId, $graceId, $idleSeconds, $maxAgeSeconds, forUpdate: true);
            if ($grace === null) {
                $this->deleteById($userId, $sessionId, $graceId);
            }
            return $grace;
        });
    }

    private function deleteById(int $userId, string $sessionId, string $graceId): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM vault_unlock_grace_keys WHERE user_id = :user_id AND session_id = :session_id AND grace_id = :grace_id');
        $stmt->execute([':user_id' => $userId, ':session_id' => $sessionId, ':grace_id' => $graceId]);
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
            'DELETE g FROM user_sessions s
             STRAIGHT_JOIN vault_unlock_grace_keys g ON g.session_id = s.session_id AND g.user_id = s.user_id
             WHERE s.user_id = :user_id
               AND (s.revoked_at IS NOT NULL OR s.expires_at <= UTC_TIMESTAMP()
                    OR g.last_active_at <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL :idle SECOND)
                    OR g.created_at <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL :max SECOND))'
        );
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':idle', $idleSeconds, PDO::PARAM_INT);
        $stmt->bindValue(':max', $maxAgeSeconds, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->rowCount();
    }

    /** Match the session-before-grace lock order used by device removal. */
    private function lockLiveSession(int $userId, string $sessionId): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT id FROM user_sessions WHERE session_id = :session_id AND user_id = :user_id
             AND revoked_at IS NULL AND expires_at > UTC_TIMESTAMP() FOR UPDATE'
        );
        $stmt->execute([':session_id' => $sessionId, ':user_id' => $userId]);
        return $stmt->fetchColumn() !== false;
    }

    private function transaction(callable $operation): mixed
    {
        $ownTransaction = !$this->pdo->inTransaction();
        if ($ownTransaction) $this->pdo->beginTransaction();
        try {
            $result = $operation();
            if ($ownTransaction) $this->pdo->commit();
            return $result;
        } catch (\Throwable $e) {
            if ($ownTransaction && $this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }
}
