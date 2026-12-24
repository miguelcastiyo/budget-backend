<?php

declare(strict_types=1);

use App\Auth\AuthContext;
use App\Http\HttpException;
use App\Privacy\EncryptedRecordRepository;
use App\Privacy\EncryptedRecordService;
use App\Privacy\FinancialPrivacyStateService;
use App\Privacy\VaultCryptoProfile;
use App\Privacy\VaultRepository;
use App\Security\AuditLogger;

if (getenv('PRIVACY_PARITY_TEST') !== '1') { fwrite(STDERR, "Refusing encrypted batch test: set PRIVACY_PARITY_TEST=1\n"); exit(2); }
$dsn = (string) getenv('DB_DSN');
if (!preg_match('/^mysql:.*dbname=([^;]+)/', $dsn, $match) || !str_ends_with($match[1], '_privacy_parity_test')) { fwrite(STDERR, "DB_DSN must point to the dedicated *_privacy_parity_test database\n"); exit(2); }
require __DIR__ . '/../src/bootstrap.php';
$pdo = new PDO($dsn, (string) getenv('DB_USER'), (string) getenv('DB_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$suffix = bin2hex(random_bytes(6));
$pdo->prepare("INSERT INTO users (email,display_name,email_verified,role,is_active,financial_privacy_state) VALUES (:email,'Phase 6B Batch Test',1,'member',1,'vault_setup_required')")->execute([':email'=>"phase6b-batch-{$suffix}@example.test"]);
$userId = (int) $pdo->lastInsertId();
$pdo->prepare('INSERT INTO password_credentials (user_id, password_hash) VALUES (:user_id, :password_hash)')->execute([':user_id'=>$userId, ':password_hash'=>password_hash('phase6b-test', PASSWORD_DEFAULT)]);
function batchB64(string $bytes): string { return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '='); }
function batchEnvelope(string $vault, string $id, int $revision, ?string $ciphertext = null): array { return ['vault_id'=>$vault,'record_id'=>$id,'envelope_version'=>1,'record_revision'=>$revision,'iv'=>batchB64(str_repeat('i',12)),'ciphertext'=>batchB64($ciphertext ?? random_bytes(40)),'sync_sequence'=>'0','deleted'=>false]; }
function batchError(callable $fn, string $code, int $status): HttpException
{
    try {
        $fn();
    } catch (HttpException $e) {
        if ($e->errorCode !== $code || $e->status !== $status) {
            throw new RuntimeException("expected {$status} {$code}, got {$e->status} {$e->errorCode}");
        }
        return $e;
    }
    throw new RuntimeException("expected {$status} {$code}");
}

try {
    $vaultId = "vault_batch_{$suffix}"; $vaults = new VaultRepository($pdo);
    $vaults->create($userId, $vaultId, ['crypto_profile_version'=>1,'passphrase_kdf'=>'PBKDF2','passphrase_kdf_hash'=>'SHA-256','passphrase_kdf_iterations'=>VaultCryptoProfile::KDF_ITERATIONS,'passphrase_wrap_algorithm'=>'AES-KW','passphrase_kdf_salt'=>str_repeat('s',32),'passphrase_wrapped_vault_key'=>str_repeat('p',40),'recovery_wrap_algorithm'=>'AES-KW','recovery_wrapped_vault_key'=>str_repeat('r',40)]);
    $pdo->prepare("UPDATE users SET financial_privacy_state = 'encrypted' WHERE id = :id")->execute([':id' => $userId]);
    $service = new EncryptedRecordService($pdo, new EncryptedRecordRepository($pdo), $vaults, new FinancialPrivacyStateService($pdo), new AuditLogger($pdo));
    $auth = new AuthContext(['id'=>$userId,'role'=>'member'], 'session', "batch-session-{$suffix}");
    $a = 'rec_' . str_repeat('a', 18); $b = 'rec_' . str_repeat('b', 18); $batchKey = 'mut_' . str_repeat('k', 18);
    $payload = [
        'idempotency_key' => $batchKey,
        'creates' => [
            ['envelope' => batchEnvelope($vaultId, $a, 1), 'idempotency_key' => 'mut_' . str_repeat('1', 18)],
            ['envelope' => batchEnvelope($vaultId, $b, 1), 'idempotency_key' => 'mut_' . str_repeat('2', 18)],
        ],
        'updates' => [],
        'tombstones' => [],
    ];
    $created = $service->batch($auth, $payload);
    if (count($created['records']) !== 2 || $created['records'][0]['sync_sequence'] !== '1' || $created['records'][1]['sync_sequence'] !== '2') throw new RuntimeException('batch create sequence failed');
    $reordered = array_reverse($payload, true);
    $reordered['creates'][0]['envelope'] = array_reverse($payload['creates'][0]['envelope'], true);
    foreach ([$payload, $reordered] as $retryPayload) {
        $retry = $service->batch($auth, $retryPayload);
        if ($retry['idempotent'] !== true || $retry['records'] !== $created['records']) {
            throw new RuntimeException('A matching batch retry must return the original records');
        }
    }

    $reorderedList = array_replace($payload, ['creates' => array_reverse($payload['creates'])]);
    $changedCiphertext = $payload;
    $changedCiphertext['creates'][0]['envelope']['ciphertext'] = batchB64(random_bytes(40));
    foreach ([$reorderedList, $changedCiphertext, array_replace($payload, ['creates' => []])] as $conflict) {
        batchError(fn() => $service->batch($auth, $conflict), 'ENCRYPTED_BATCH_IDEMPOTENCY_CONFLICT', 409);
    }

    $legacyKey = 'mut_' . str_repeat('l', 18);
    $legacy = $pdo->prepare('INSERT INTO encrypted_record_batches (user_id, idempotency_key, result_json) VALUES (:user_id, :key, :result)');
    $legacy->execute([':user_id' => $userId, ':key' => $legacyKey, ':result' => json_encode($created, JSON_THROW_ON_ERROR)]);
    batchError(fn() => $service->batch($auth, array_replace($payload, ['idempotency_key' => $legacyKey])), 'ENCRYPTED_BATCH_IDEMPOTENCY_CONFLICT', 409);

    $valid = batchEnvelope($vaultId,$a,2); $stale = batchEnvelope($vaultId,$b,2);
    $invalid = [
        'idempotency_key' => 'mut_' . str_repeat('c', 18),
        'creates' => [],
        'updates' => [
            ['envelope' => $valid, 'expected_revision' => 1, 'idempotency_key' => 'mut_' . str_repeat('3', 18)],
            ['envelope' => $stale, 'expected_revision' => 0, 'idempotency_key' => 'mut_' . str_repeat('4', 18)],
        ],
        'tombstones' => [],
    ];
    batchError(fn() => $service->batch($auth, $invalid), 'ENCRYPTED_RECORD_PAYLOAD_INVALID', 422);
    $outOfRange = $invalid;
    $outOfRange['updates'][1]['expected_revision'] = PHP_INT_MAX;
    batchError(fn() => $service->batch($auth, $outOfRange), 'ENCRYPTED_RECORD_PAYLOAD_INVALID', 422);
    batchError(fn() => $service->update($auth, $b, $outOfRange['updates'][1]), 'ENCRYPTED_RECORD_PAYLOAD_INVALID', 422);
    batchError(fn() => $service->delete($auth, $b, $outOfRange['updates'][1]), 'ENCRYPTED_RECORD_PAYLOAD_INVALID', 422);
    $nonInteger = $invalid;
    $nonInteger['updates'][1]['expected_revision'] = true;
    batchError(fn() => $service->batch($auth, $nonInteger), 'ENCRYPTED_RECORD_PAYLOAD_INVALID', 422);
    $nonInteger['updates'][1]['expected_revision'] = 1;
    $nonInteger['updates'][1]['envelope']['record_revision'] = 2.5;
    batchError(fn() => $service->batch($auth, $nonInteger), 'ENCRYPTED_RECORD_PAYLOAD_INVALID', 422);
    batchError(fn() => $service->sync($auth, str_repeat('9', 19), 10), 'ENCRYPTED_SYNC_CURSOR_INVALID', 422);

    $rows = $pdo->prepare('SELECT record_id,record_revision,sync_sequence FROM encrypted_financial_records WHERE user_id=:user_id ORDER BY record_id'); $rows->execute([':user_id'=>$userId]);
    foreach ($rows->fetchAll() as $row) if ((int)$row['record_revision'] !== 1 || (int)$row['sync_sequence'] > 2) throw new RuntimeException('failed batch partially persisted');
    $all = $service->sync($auth, '0', 10); if (count($all['changes']) !== 2 || $all['next_cursor'] !== '2') throw new RuntimeException('batch sync sequence integrity failed');
    $invalid['updates'][1]['expected_revision'] = 1;
    $corrected = $service->batch($auth, $invalid);
    if ($corrected['idempotent'] !== false || array_column($corrected['records'], 'sync_sequence') !== ['3', '4']) {
        throw new RuntimeException('A failed batch held its key or consumed a sync sequence');
    }
    $batchMutation = static function (string $list, array $item, string $key) use ($auth, $service): array {
        $payload = ['idempotency_key' => $key, 'creates' => [], 'updates' => [], 'tombstones' => []];
        $payload[$list][] = $item;
        return $service->batch($auth, $payload);
    };

    $updatedViaBatch = $invalid['updates'][0];
    $same = $service->update($auth, $a, $updatedViaBatch);
    if ($same !== $corrected['records'][0] + ['idempotent' => true]) {
        throw new RuntimeException('single update could not replay a matching batch mutation');
    }

    $staleUpdate = array_replace($updatedViaBatch, ['idempotency_key' => 'mut_' . str_repeat('s', 18)]);
    $staleBatch = batchError(fn() => $batchMutation('updates', $staleUpdate, 'mut_' . str_repeat('t', 18)), 'ENCRYPTED_RECORD_REVISION_CONFLICT', 409);
    $staleSingle = batchError(fn() => $service->update($auth, $a, $staleUpdate), 'ENCRYPTED_RECORD_REVISION_CONFLICT', 409);
    if ($staleBatch->details() !== $staleSingle->details() || $staleBatch->details() !== [['field' => 'current_revision', 'message' => '2']]) {
        throw new RuntimeException('single and batch revision conflict details differ');
    }

    $delete = ['record_id' => $a, 'expected_revision' => 2, 'idempotency_key' => 'mut_' . str_repeat('d', 18)];
    $deleted = $service->delete($auth, $a, $delete);
    $replayed = $batchMutation('tombstones', $delete, 'mut_' . str_repeat('r', 18));
    if ($replayed['records'] !== [$deleted] || $replayed['idempotent'] || $deleted['sync_sequence'] !== '5') {
        throw new RuntimeException('batch could not replay a matching single-record tombstone');
    }
    $newKeyDelete = array_replace($delete, ['idempotency_key' => 'mut_' . str_repeat('f', 18)]);
    batchError(fn() => $batchMutation('tombstones', $newKeyDelete, 'mut_' . str_repeat('z', 18)), 'ENCRYPTED_RECORD_TOMBSTONED', 409);
    batchError(fn() => $batchMutation('updates', $updatedViaBatch, 'mut_' . str_repeat('u', 18)), 'ENCRYPTED_RECORD_TOMBSTONED', 409);
    batchError(fn() => $batchMutation('creates', $payload['creates'][0], 'mut_' . str_repeat('v', 18)), 'ENCRYPTED_RECORD_TOMBSTONED', 409);

    $atEnd = $service->sync($auth, '4', 10);
    if ($atEnd['next_cursor'] !== '5' || $atEnd['changes'] !== [$deleted]) {
        throw new RuntimeException('a conflict or per-record retry changed committed sync state');
    }

    echo "Encrypted record batch tests passed\n";
} finally {
    $pdo->prepare('DELETE FROM encrypted_record_batches WHERE user_id=:id')->execute([':id'=>$userId]);
    $pdo->prepare('DELETE FROM encrypted_financial_records WHERE user_id=:id')->execute([':id'=>$userId]);
    $pdo->prepare('DELETE FROM encrypted_record_sync_state WHERE user_id=:id')->execute([':id'=>$userId]);
    $pdo->prepare('DELETE FROM user_financial_vaults WHERE user_id=:id')->execute([':id'=>$userId]);
    $pdo->prepare('DELETE FROM password_credentials WHERE user_id=:id')->execute([':id'=>$userId]);
    $pdo->prepare('DELETE FROM users WHERE id=:id')->execute([':id'=>$userId]);
}
