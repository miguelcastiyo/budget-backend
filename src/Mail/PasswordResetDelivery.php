<?php

declare(strict_types=1);

namespace App\Mail;

use App\Core\Config;
use App\Support\Str;
use PDO;
use RuntimeException;

final class PasswordResetDelivery
{
    private const BATCH_SIZE = 10;
    private const LOCK_NAME = 'budget_password_reset_delivery';
    private readonly ?string $queueKey;

    public function __construct(private readonly PDO $pdo, private readonly Config $config, private readonly Mailer $mailer)
    {
        $configuredKey = (string) $config->get('PASSWORD_RESET_DELIVERY_KEY', '');
        if ($configuredKey !== '' && preg_match('/\A[0-9a-f]{64}\z/i', $configuredKey) !== 1) {
            throw new RuntimeException('PASSWORD_RESET_DELIVERY_KEY must be 32 bytes encoded as hex');
        }
        $this->queueKey = $configuredKey === '' ? null : hex2bin($configuredKey);
    }

    public function queuedToken(string $requestId): ?string
    {
        // A retry can reproduce the same link while the database stores only its hash.
        return $this->queueKey === null ? null : hash_hmac('sha256', 'budget/password-reset/v1/' . $requestId, $this->queueKey);
    }

    /** @return array{sent: int, retrying: int, skipped: int} */
    public function run(): array
    {
        if ($this->queueKey === null) {
            throw new RuntimeException('PASSWORD_RESET_DELIVERY_KEY is required for the password reset worker');
        }
        $counts = ['sent' => 0, 'retrying' => 0, 'skipped' => 0];
        $lock = $this->pdo->prepare('SELECT GET_LOCK(:name, 0)');
        $lock->execute([':name' => self::LOCK_NAME]);
        if ((int) $lock->fetchColumn() !== 1) {
            return $counts;
        }

        try {
            $next = $this->pdo->prepare(
                "SELECT r.id, r.request_id, r.reset_token_hash, r.expires_at, u.email, u.display_name,
                        (r.expires_at > UTC_TIMESTAMP() AND u.is_active = 1 AND pc.user_id IS NOT NULL) AS eligible
                 FROM password_reset_requests r
                 JOIN users u ON u.id = r.user_id
                 LEFT JOIN password_credentials pc ON pc.user_id = r.user_id
                 WHERE r.status = 'pending' AND r.delivery_after <= UTC_TIMESTAMP()
                 ORDER BY r.delivery_after, r.id LIMIT 1"
            );
            $finish = $this->pdo->prepare('UPDATE password_reset_requests SET delivery_after = NULL WHERE id = :id');
            $retry = $this->pdo->prepare(
                "UPDATE password_reset_requests SET delivery_after = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 MINUTE)
                 WHERE id = :id AND status = 'pending'"
            );
            for ($i = 0; $i < self::BATCH_SIZE; $i++) {
                $next->execute();
                $job = $next->fetch();
                $next->closeCursor();
                if (!$job) {
                    break;
                }
                $id = [':id' => $job['id']];
                if ((int) $job['eligible'] !== 1) {
                    $finish->execute($id);
                    $counts['skipped']++;
                    continue;
                }

                $token = $this->queuedToken((string) $job['request_id']);
                try {
                    if ($token === null || !hash_equals((string) $job['reset_token_hash'], Str::hashSha256($token))) {
                        throw new RuntimeException('Password reset delivery key does not match queued link');
                    }
                    $this->send((string) $job['email'], $token, (string) $job['expires_at'], (string) $job['display_name']);
                } catch (RuntimeException) {
                    $retry->execute($id);
                    $counts['retrying']++;
                    continue;
                }
                $finish->execute($id);
                $counts['sent']++;
            }
        } finally {
            $release = $this->pdo->prepare('SELECT RELEASE_LOCK(:name)');
            $release->execute([':name' => self::LOCK_NAME]);
        }

        return $counts;
    }

    public function send(string $to, string $token, string $expiresAt, string $name): void
    {
        $appUrl = rtrim((string) $this->config->get('APP_URL', 'http://localhost:8000'), '/');
        $url = $appUrl . '/password-reset/' . rawurlencode($token);
        $this->mailer->send(
            $to,
            PasswordResetEmailTemplate::SUBJECT,
            PasswordResetEmailTemplate::text($url, $expiresAt, $name),
            PasswordResetEmailTemplate::html($url, $expiresAt, $name)
        );
    }
}
