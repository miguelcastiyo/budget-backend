<?php

declare(strict_types=1);

namespace App\Maintenance;

use App\Core\Config;
use App\Privacy\UnlockGraceService;
use PDO;
use RuntimeException;

/**
 * Deletes data the application no longer needs once it has expired: old
 * sessions, consumed or expired challenges and verification requests, batch
 * idempotency results, audit logs past their retention period, and idle
 * rate-limit state files. Run it from cron through scripts/prune_expired.php.
 *
 * Every rule keys off an expiry, revocation or creation time well in the past,
 * so nothing a live request can still use is removed. Rows are deleted in
 * small batches to keep lock times short.
 */
final class RetentionPruner
{
    private const BATCH_SIZE = 1000;
    private const LOCK_NAME = 'budget_retention_prune';

    /** WebAuthn and passkey challenges live for minutes; keep a day for diagnosis. */
    public const CHALLENGE_GRACE_SECONDS = 86400;

    /** Longer than any rate-limit window, so an idle file can only hold a finished window. */
    public const RATE_LIMIT_FILE_IDLE_SECONDS = 86400;

    /** Audit logs are never pruned younger than this, whatever the configuration says. */
    public const MIN_AUDIT_LOG_RETENTION_DAYS = 30;

    public function __construct(
        private readonly PDO $pdo,
        private readonly Config $config,
        private readonly string $rateLimitDirectory
    ) {
    }

    /**
     * @return array<string, int> rows or files removed, per target
     */
    public function run(?int $now = null): array
    {
        $now ??= time();
        $expiredDays = max(1, $this->config->getInt('RETENTION_EXPIRED_DAYS', 30));
        $batchReplayDays = max(1, $this->config->getInt('RETENTION_BATCH_REPLAY_DAYS', 7));
        $auditDays = $this->config->getInt('AUDIT_LOG_RETENTION_DAYS', 365);

        $expiredCutoff = self::utc($now - $expiredDays * 86400);
        $challengeCutoff = self::utc($now - self::CHALLENGE_GRACE_SECONDS);

        $this->acquireLock();
        try {
            $removed = [
                // Expired or revoked long ago. Unlock grace keys cascade with their session.
                'user_sessions' => $this->deleteInBatches(
                    'user_sessions',
                    'expires_at < :expired_cutoff OR (revoked_at IS NOT NULL AND revoked_at < :revoked_cutoff)',
                    [':expired_cutoff' => $expiredCutoff, ':revoked_cutoff' => $expiredCutoff]
                ),
                'vault_unlock_grace_keys' => $this->pruneUnlockGrace($now),
                'webauthn_challenges' => $this->deleteInBatches('webauthn_challenges', 'expires_at < :cutoff', [':cutoff' => $challengeCutoff]),
                'google_session_challenges' => $this->deleteInBatches('google_session_challenges', 'expires_at < :cutoff', [':cutoff' => $challengeCutoff]),
                'passkey_challenges' => $this->deleteInBatches('passkey_challenges', 'expires_at < :cutoff', [':cutoff' => $challengeCutoff]),
                'email_change_requests' => $this->deleteInBatches('email_change_requests', 'expires_at < :cutoff', [':cutoff' => $expiredCutoff]),
                'password_reset_requests' => $this->deleteInBatches('password_reset_requests', 'expires_at < :cutoff', [':cutoff' => $expiredCutoff]),
                // Stored only so a retried batch gets its original answer. A retry
                // after this window is still safe: every item carries its own
                // expected revision and idempotency key.
                'encrypted_record_batches' => $this->deleteInBatches(
                    'encrypted_record_batches',
                    'created_at < :cutoff',
                    [':cutoff' => self::utc($now - $batchReplayDays * 86400)]
                ),
                // 0 (or less) keeps audit logs forever.
                'audit_logs' => $auditDays > 0
                    ? $this->deleteInBatches(
                        'audit_logs',
                        'created_at < :cutoff',
                        [':cutoff' => self::utc($now - max(self::MIN_AUDIT_LOG_RETENTION_DAYS, $auditDays) * 86400)]
                    )
                    : 0,
            ];
        } finally {
            $this->releaseLock();
        }

        $removed['rate_limit_files'] = $this->pruneRateLimitFiles($now);

        return $removed;
    }

    private function pruneUnlockGrace(int $now): int
    {
        $idleSeconds = $this->config->getInt('VAULT_UNLOCK_GRACE_IDLE_SECONDS', UnlockGraceService::DEFAULT_IDLE_SECONDS);
        $maxHours = $this->config->getInt('VAULT_UNLOCK_GRACE_MAX_HOURS', UnlockGraceService::DEFAULT_MAX_HOURS);
        if ($idleSeconds <= 0 || $maxHours <= 0) {
            return 0;
        }
        return $this->deleteInBatches(
            'vault_unlock_grace_keys',
            'last_active_at <= :idle_cutoff OR created_at <= :age_cutoff',
            [':idle_cutoff' => self::utc($now - $idleSeconds), ':age_cutoff' => self::utc($now - $maxHours * 3600)]
        );
    }

    /** @param array<string, string> $params */
    private function deleteInBatches(string $table, string $where, array $params): int
    {
        $statement = $this->pdo->prepare('DELETE FROM ' . $table . ' WHERE ' . $where . ' LIMIT ' . self::BATCH_SIZE);
        $total = 0;
        do {
            $statement->execute($params);
            $deleted = $statement->rowCount();
            $total += $deleted;
        } while ($deleted === self::BATCH_SIZE);

        return $total;
    }

    /**
     * Removes rate-limit and proxy-monitor state files untouched for a day.
     * A file is only removed while holding its lock, and only if it is still
     * idle once the lock is held, so an in-flight hit is never discarded.
     */
    private function pruneRateLimitFiles(int $now): int
    {
        if (!is_dir($this->rateLimitDirectory)) {
            return 0;
        }

        $entries = scandir($this->rateLimitDirectory);
        if ($entries === false) {
            return 0;
        }

        $removed = 0;
        foreach ($entries as $entry) {
            if (preg_match('/^(?:[0-9a-f]{64}\.json|proxy-secret-rejected-[A-Za-z0-9_-]+\.stamp)$/', $entry) !== 1) {
                continue;
            }

            $path = $this->rateLimitDirectory . '/' . $entry;
            $modified = @filemtime($path);
            if ($modified === false || $now - $modified < self::RATE_LIMIT_FILE_IDLE_SECONDS) {
                continue;
            }

            $handle = @fopen($path, 'r');
            if ($handle === false) {
                continue;
            }
            try {
                if (!flock($handle, LOCK_EX | LOCK_NB)) {
                    continue;
                }
                clearstatcache(true, $path);
                $modified = @filemtime($path);
                if ($modified !== false && $now - $modified >= self::RATE_LIMIT_FILE_IDLE_SECONDS && @unlink($path)) {
                    $removed++;
                }
                flock($handle, LOCK_UN);
            } finally {
                fclose($handle);
            }
        }

        return $removed;
    }

    /** Two overlapping runs would only race on the same deletes; refuse the second. */
    private function acquireLock(): void
    {
        $statement = $this->pdo->prepare('SELECT GET_LOCK(:name, 0)');
        $statement->execute([':name' => self::LOCK_NAME]);
        if ((int) $statement->fetchColumn() !== 1) {
            throw new RuntimeException('Another retention prune is already running');
        }
    }

    private function releaseLock(): void
    {
        $statement = $this->pdo->prepare('SELECT RELEASE_LOCK(:name)');
        $statement->execute([':name' => self::LOCK_NAME]);
    }

    /** Database timestamps are UTC (see Connection::make). */
    private static function utc(int $timestamp): string
    {
        return gmdate('Y-m-d H:i:s', $timestamp);
    }
}
