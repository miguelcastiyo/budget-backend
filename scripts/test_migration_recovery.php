<?php

declare(strict_types=1);

use App\Auth\SessionIssuer;
use App\Core\Config;
use App\Database\Connection;
use App\Http\Request;

$dsn = (string) getenv('DB_DSN');
if (!preg_match('/^mysql:.*(?:^|;)dbname=budget_migration_recovery_test(?:;|$)/', $dsn)) {
    fwrite(STDERR, "Set DB_DSN to the disposable budget_migration_recovery_test database.\n");
    exit(2);
}

require __DIR__ . '/../src/bootstrap.php';

function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function migrate(): string
{
    $process = proc_open([PHP_BINARY, __DIR__ . '/migrate.php'], [1 => ['pipe', 'w'], 2 => STDERR], $pipes);
    check(is_resource($process), 'Could not start the migration runner');
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    check(proc_close($process) === 0, 'Migration runner failed: ' . $output);
    return $output;
}

$config = Config::load(dirname(__DIR__));
$pdo = Connection::make($config);
check($pdo->query('SELECT DATABASE()')->fetchColumn() === 'budget_migration_recovery_test', 'Unexpected migration test database');
check($pdo->query('SHOW FULL TABLES')->fetchColumn() === false, 'Migration recovery requires an empty test database');
check(str_contains(migrate(), 'Schema applied successfully'), 'Could not bootstrap the fresh database');

$pdo->exec("INSERT INTO users (email, display_name) VALUES ('migration-test@example.test', 'Migration Test')");
$userId = (int) $pdo->lastInsertId();
$session = (new SessionIssuer($pdo, $config))->create($userId, 'native', new Request('GET', '/', '', [], [], [], [], []));
$sessionHash = $pdo->prepare('SELECT recent_auth_token_hash FROM user_sessions WHERE session_id = ?');
$sessionHash->execute([$session['session_id']]);
$hashBefore = $sessionHash->fetchColumn();
check(is_string($hashBefore) && $hashBefore !== '', 'Missing session proof fixture');

$pdo->exec('DROP TABLE google_session_challenges');
$pdo->exec('ALTER TABLE user_sessions DROP COLUMN recent_auth_expires_at');
$pdo->exec('ALTER TABLE encrypted_record_batches MODIFY COLUMN idempotency_key VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL');
$insertBatch = $pdo->prepare('INSERT INTO encrypted_record_batches (user_id, idempotency_key, request_digest, result_json) VALUES (?, ?, ?, ?)');
$batchDigest = hash('sha256', '{"creates":[],"idempotency_key":"batch_Existing","tombstones":[],"updates":[]}');
$batchResult = '{"records":[],"idempotent":false}';
$insertBatch->execute([$userId, 'batch_Existing', $batchDigest, $batchResult]);
$pdo->exec("DELETE FROM schema_migrations WHERE migration_name IN (
    '20261222_harden_session_authentication.sql', '20261224_make_encrypted_batch_keys_case_sensitive.sql'
)");

$output = migrate();
check(str_contains($output, 'Applied migration: 20261222_harden_session_authentication.sql'), 'Interrupted session migration was not recorded');
check(str_contains($output, 'Applied migration: 20261224_make_encrypted_batch_keys_case_sensitive.sql'), 'Batch key migration was not recorded');
$sessionHash->execute([$session['session_id']]);
check($sessionHash->fetchColumn() === $hashBefore, 'Retry changed the existing session proof data');
$pdo->query('SELECT recent_auth_expires_at FROM user_sessions LIMIT 1');
$pdo->query('SELECT challenge_id FROM google_session_challenges LIMIT 1');
$batch = $pdo->query('SELECT request_digest, result_json FROM encrypted_record_batches')->fetch();
check($batch === ['request_digest' => $batchDigest, 'result_json' => $batchResult], 'Migration changed an existing batch replay');
$insertBatch->execute([$userId, 'batch_existing', null, $batchResult]);
$keys = $pdo->query('SELECT idempotency_key FROM encrypted_record_batches ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
check($keys === ['batch_Existing', 'batch_existing'], 'Migration did not preserve and distinguish existing batch keys');

// Retry with both columns present, first with the challenge table missing and then with it present.
$pdo->exec('DROP TABLE google_session_challenges');
for ($attempt = 0; $attempt < 2; $attempt++) {
    $pdo->exec("DELETE FROM schema_migrations WHERE migration_name = '20261222_harden_session_authentication.sql'");
    check(str_contains(migrate(), 'Applied migration: 20261222_harden_session_authentication.sql'), 'Could not resume session migration with existing columns');
}
check(str_contains(migrate(), 'No pending migrations'), 'Migration retry left pending files');

echo "Migration recovery tests passed\n";
