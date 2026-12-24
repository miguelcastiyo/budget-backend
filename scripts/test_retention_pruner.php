<?php

declare(strict_types=1);

// Retention prune: removes only data that expired, was revoked or was created
// well past its retention boundary, and keeps everything a live request can
// still use.

use App\Core\Config;
use App\Maintenance\RetentionPruner;

if (getenv('PRIVACY_PARITY_TEST') !== '1') {
    fwrite(STDOUT, "Skipping retention prune test: set PRIVACY_PARITY_TEST=1\n");
    exit(0);
}

$dsn = (string) getenv('DB_DSN');
if (!preg_match('/^mysql:.*dbname=([^;]+)/', $dsn, $match) || !str_ends_with($match[1], '_privacy_parity_test')) {
    fwrite(STDERR, "DB_DSN must point to the dedicated *_privacy_parity_test database\n");
    exit(2);
}

require __DIR__ . '/../src/bootstrap.php';

$pdo = new PDO($dsn, (string) getenv('DB_USER'), (string) getenv('DB_PASS'), [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
$pdo->exec("SET time_zone = '+00:00'");

function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$now = time();
$at = static fn(int $secondsFromNow): string => gmdate('Y-m-d H:i:s', $now + $secondsFromNow);
$day = 86400;
$suffix = bin2hex(random_bytes(6));
$rateDir = sys_get_temp_dir() . '/retention-prune-' . $suffix;
mkdir($rateDir, 0700, true);

$pdo->prepare("INSERT INTO users (email, display_name, email_verified, role, is_active, financial_privacy_state) VALUES (:email, 'Retention Test', 1, 'member', 1, 'vault_setup_required')")
    ->execute([':email' => 'retention-' . $suffix . '@example.test']);
$userId = (int) $pdo->lastInsertId();

$session = static function (string $name, string $expiresAt, ?string $revokedAt) use ($pdo, $userId, $suffix): string {
    $sessionId = 'ses_' . $name . '_' . $suffix;
    $pdo->prepare('INSERT INTO user_sessions (session_id, user_id, device_id, session_secret_hash, client_type, expires_at, revoked_at) VALUES (:id, :user_id, :device, :hash, \'web\', :expires_at, :revoked_at)')
        ->execute([':id' => $sessionId, ':user_id' => $userId, ':device' => 'dev_' . $suffix, ':hash' => hash('sha256', $sessionId), ':expires_at' => $expiresAt, ':revoked_at' => $revokedAt]);
    return $sessionId;
};
$exists = static function (string $table, string $column, string $value) use ($pdo): bool {
    $statement = $pdo->prepare("SELECT COUNT(*) FROM {$table} WHERE {$column} = :value");
    $statement->execute([':value' => $value]);
    return (int) $statement->fetchColumn() > 0;
};

try {
    $live = $session('live', $at(7 * $day), null);
    $recentlyExpired = $session('recent', $at(-2 * $day), null);
    $oldExpired = $session('old', $at(-31 * $day), null);
    $oldRevoked = $session('revoked', $at(30 * $day), $at(-31 * $day));
    $recentlyRevoked = $session('revoked_recent', $at(30 * $day), $at(-2 * $day));

    $pdo->prepare('INSERT INTO vault_unlock_grace_keys (grace_id, user_id, session_id, device_id, grace_key, created_at, last_active_at) VALUES (:grace_id, :user_id, :session_id, :device, :grace_key, :created, :last_active)')
        ->execute([':grace_id' => 'grc_' . $suffix, ':user_id' => $userId, ':session_id' => $oldExpired, ':device' => 'dev_' . $suffix, ':grace_key' => random_bytes(32), ':created' => $at(-40 * $day), ':last_active' => $at(-40 * $day)]);

    $idleGraceSession = $session('grace_idle', $at($day), null);
    $agedGraceSession = $session('grace_aged', $at($day), null);
    $grace = $pdo->prepare(
        'INSERT INTO vault_unlock_grace_keys (grace_id, user_id, session_id, device_id, grace_key, created_at, last_active_at)
         VALUES (:id, :user_id, :session_id, :device, :key, :created, :last_active)'
    );
    foreach ([
        'current' => [$live, -180, -60],
        'idle' => [$idleGraceSession, -900, -600],
        'aged' => [$agedGraceSession, -12 * 3600, -60],
    ] as $label => [$sessionId, $created, $lastActive]) {
        $grace->execute([
            ':id' => "grace_{$label}_{$suffix}", ':user_id' => $userId, ':session_id' => $sessionId, ':device' => 'dev_' . $suffix,
            ':key' => str_repeat('g', 32), ':created' => $at($created), ':last_active' => $at($lastActive),
        ]);
    }

    $challenge = $pdo->prepare('INSERT INTO webauthn_challenges (user_id, session_id, purpose, challenge, options_json, expires_at) VALUES (:user_id, :session_id, \'quick_unlock_assertion\', :challenge, \'{}\', :expires_at)');
    $challenge->execute([':user_id' => $userId, ':session_id' => $live, ':challenge' => random_bytes(32), ':expires_at' => $at(-2 * $day)]);
    $oldChallengeId = (string) $pdo->lastInsertId();
    $challenge->execute([':user_id' => $userId, ':session_id' => $live, ':challenge' => random_bytes(32), ':expires_at' => $at(300)]);
    $liveChallengeId = (string) $pdo->lastInsertId();

    $passkeyChallenge = $pdo->prepare('INSERT INTO passkey_challenges (challenge_id, purpose, user_id, challenge, options_json, expires_at, created_at) VALUES (:id, \'authentication\', NULL, :challenge, \'{}\', :expires_at, :created_at)');
    $passkeyChallenge->execute([':id' => 'pkc_old_' . $suffix, ':challenge' => random_bytes(32), ':expires_at' => $at(-2 * $day), ':created_at' => $at(-2 * $day)]);
    $passkeyChallenge->execute([':id' => 'pkc_live_' . $suffix, ':challenge' => random_bytes(32), ':expires_at' => $at(300), ':created_at' => $at(0)]);

    $emailChange = $pdo->prepare('INSERT INTO email_change_requests (request_id, user_id, new_email, verification_code_hash, expires_at) VALUES (:id, :user_id, :email, :hash, :expires_at)');
    $emailChange->execute([':id' => 'ecr_old_' . $suffix, ':user_id' => $userId, ':email' => 'old-' . $suffix . '@example.test', ':hash' => hash('sha256', 'a'), ':expires_at' => $at(-31 * $day)]);
    $emailChange->execute([':id' => 'ecr_live_' . $suffix, ':user_id' => $userId, ':email' => 'new-' . $suffix . '@example.test', ':hash' => hash('sha256', 'b'), ':expires_at' => $at(900)]);

    $reset = $pdo->prepare('INSERT INTO password_reset_requests (request_id, user_id, reset_token_hash, expires_at) VALUES (:id, :user_id, :hash, :expires_at)');
    $reset->execute([':id' => 'prr_old_' . $suffix, ':user_id' => $userId, ':hash' => hash('sha256', 'old' . $suffix), ':expires_at' => $at(-31 * $day)]);
    $reset->execute([':id' => 'prr_live_' . $suffix, ':user_id' => $userId, ':hash' => hash('sha256', 'live' . $suffix), ':expires_at' => $at(900)]);

    $batch = $pdo->prepare('INSERT INTO encrypted_record_batches (user_id, idempotency_key, result_json, created_at) VALUES (:user_id, :key, \'{}\', :created_at)');
    $batch->execute([':user_id' => $userId, ':key' => 'batch_old_' . $suffix, ':created_at' => $at(-8 * $day)]);
    $batch->execute([':user_id' => $userId, ':key' => 'batch_live_' . $suffix, ':created_at' => $at(-1 * $day)]);

    $audit = $pdo->prepare('INSERT INTO audit_logs (event_id, actor_user_id, actor_auth_type, action, target_type, created_at) VALUES (:id, :user_id, \'session\', \'retention.test\', \'user\', :created_at)');
    $audit->execute([':id' => 'evt_old_' . $suffix, ':user_id' => $userId, ':created_at' => $at(-366 * $day)]);
    $audit->execute([':id' => 'evt_kept_' . $suffix, ':user_id' => $userId, ':created_at' => $at(-200 * $day)]);

    $idleFile = $rateDir . '/' . hash('sha256', 'idle') . '.json';
    $activeFile = $rateDir . '/' . hash('sha256', 'active') . '.json';
    $idleStamp = $rateDir . '/proxy-secret-rejected-mismatch.stamp';
    $unrelated = $rateDir . '/keep-me.txt';
    foreach ([$idleFile, $activeFile, $idleStamp, $unrelated] as $file) file_put_contents($file, '{}');
    foreach ([$idleFile, $idleStamp, $unrelated] as $file) touch($file, $now - 2 * $day);

    $pruner = static fn(array $env = []): RetentionPruner => new RetentionPruner($pdo, configWith($env), $rateDir);
    $removed = $pruner()->run($now);

    check(!$exists('user_sessions', 'session_id', $oldExpired), 'long-expired session was kept');
    check(!$exists('user_sessions', 'session_id', $oldRevoked), 'long-revoked session was kept');
    check($exists('user_sessions', 'session_id', $live), 'live session was pruned');
    check($exists('user_sessions', 'session_id', $recentlyExpired), 'recently expired session was pruned');
    check($exists('user_sessions', 'session_id', $recentlyRevoked), 'recently revoked session was pruned');
    check(!$exists('vault_unlock_grace_keys', 'grace_id', 'grc_' . $suffix), 'grace key of a pruned session survived');
    check($exists('vault_unlock_grace_keys', 'grace_id', "grace_current_{$suffix}"), 'live grace key was pruned');
    check(!$exists('vault_unlock_grace_keys', 'grace_id', "grace_idle_{$suffix}"), 'idle grace key survived on a live session');
    check(!$exists('vault_unlock_grace_keys', 'grace_id', "grace_aged_{$suffix}"), 'grace key at maximum age survived');
    check($removed['vault_unlock_grace_keys'] === 2, 'expired grace key count is incorrect');
    check(!$exists('webauthn_challenges', 'id', $oldChallengeId) && $exists('webauthn_challenges', 'id', $liveChallengeId), 'webauthn challenge pruning incorrect');
    check(!$exists('passkey_challenges', 'challenge_id', 'pkc_old_' . $suffix) && $exists('passkey_challenges', 'challenge_id', 'pkc_live_' . $suffix), 'passkey challenge pruning incorrect');
    check(!$exists('email_change_requests', 'request_id', 'ecr_old_' . $suffix) && $exists('email_change_requests', 'request_id', 'ecr_live_' . $suffix), 'email change request pruning incorrect');
    check(!$exists('password_reset_requests', 'request_id', 'prr_old_' . $suffix) && $exists('password_reset_requests', 'request_id', 'prr_live_' . $suffix), 'password reset request pruning incorrect');
    check(!$exists('encrypted_record_batches', 'idempotency_key', 'batch_old_' . $suffix) && $exists('encrypted_record_batches', 'idempotency_key', 'batch_live_' . $suffix), 'batch replay pruning incorrect');
    check(!$exists('audit_logs', 'event_id', 'evt_old_' . $suffix) && $exists('audit_logs', 'event_id', 'evt_kept_' . $suffix), 'audit log retention incorrect');
    check(!is_file($idleFile) && !is_file($idleStamp), 'idle rate-limit state was kept');
    check(is_file($activeFile), 'active rate-limit state was pruned');
    check(is_file($unrelated), 'pruner removed a file it does not own');
    check($removed['user_sessions'] >= 2 && $removed['rate_limit_files'] === 2, 'prune summary counts are wrong: ' . json_encode($removed));

    // AUDIT_LOG_RETENTION_DAYS=0 keeps audit logs forever; tiny values are floored.
    $audit->execute([':id' => 'evt_ancient_' . $suffix, ':user_id' => $userId, ':created_at' => $at(-400 * $day)]);
    $audit->execute([':id' => 'evt_recent_' . $suffix, ':user_id' => $userId, ':created_at' => $at(-10 * $day)]);
    $pruner(['AUDIT_LOG_RETENTION_DAYS' => '0'])->run($now);
    check($exists('audit_logs', 'event_id', 'evt_ancient_' . $suffix), 'AUDIT_LOG_RETENTION_DAYS=0 still pruned audit logs');
    $pruner(['AUDIT_LOG_RETENTION_DAYS' => '1'])->run($now);
    check(!$exists('audit_logs', 'event_id', 'evt_ancient_' . $suffix), 'audit retention did not prune past the boundary');
    check($exists('audit_logs', 'event_id', 'evt_recent_' . $suffix), 'audit retention went below the minimum floor');

    // A second run with nothing left to do is a no-op.
    $again = $pruner()->run($now);
    check($again['rate_limit_files'] === 0, 'second run removed files again');

    echo "Retention prune tests passed\n";
} finally {
    $pdo->prepare('DELETE FROM audit_logs WHERE actor_user_id = :id')->execute([':id' => $userId]);
    foreach (['encrypted_record_batches', 'password_reset_requests', 'email_change_requests', 'webauthn_challenges', 'vault_unlock_grace_keys', 'user_sessions'] as $table) {
        $pdo->prepare("DELETE FROM {$table} WHERE user_id = :id")->execute([':id' => $userId]);
    }
    $pdo->prepare('DELETE FROM passkey_challenges WHERE challenge_id LIKE :pattern')->execute([':pattern' => 'pkc_%_' . $suffix]);
    $pdo->prepare('DELETE FROM users WHERE id = :id')->execute([':id' => $userId]);
    foreach (glob($rateDir . '/*') ?: [] as $file) @unlink($file);
    @rmdir($rateDir);
}

/** @param array<string, string> $env */
function configWith(array $env): Config
{
    $previous = [];
    foreach (['RETENTION_EXPIRED_DAYS', 'RETENTION_BATCH_REPLAY_DAYS', 'AUDIT_LOG_RETENTION_DAYS', 'VAULT_UNLOCK_GRACE_IDLE_SECONDS', 'VAULT_UNLOCK_GRACE_MAX_HOURS'] as $key) {
        $previous[$key] = getenv($key);
        putenv($key);
        unset($_ENV[$key]);
    }
    foreach ($env as $key => $value) {
        putenv($key . '=' . $value);
    }
    try {
        // Values absent from both $env and .env fall back to the pruner's defaults.
        return Config::load(sys_get_temp_dir() . '/retention-prune-no-dotenv');
    } finally {
        foreach ($previous as $key => $value) {
            $value === false ? putenv($key) : putenv($key . '=' . $value);
        }
    }
}
