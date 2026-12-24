<?php

declare(strict_types=1);

namespace App\Privacy;

use App\Auth\AuthContext;
use App\Http\HttpException;
use App\Http\Request;
use App\Security\AuditLogger;
use PDO;
use PDOException;

final class EncryptedRecordService
{
    public const MAX_CIPHERTEXT_BYTES = 262144;
    public const MAX_SYNC_LIMIT = 100;

    public function __construct(
        private readonly PDO $pdo,
        private readonly EncryptedRecordRepository $records,
        private readonly VaultRepository $vaults,
        private readonly FinancialPrivacyStateService $states,
        private readonly AuditLogger $audit
    ) {
    }

    /** @param array<string,mixed> $payload @return array<string,mixed> */
    public function create(AuthContext $auth, array $payload, ?Request $request = null): array
    {
        return $this->writeSingle($auth, 'create', $payload, null, $request);
    }

    /** @return array<string,mixed> */
    public function get(AuthContext $auth, string $recordId): array
    {
        $userId = $this->guard($auth);
        $this->validateRecordId($recordId);
        $row = $this->records->find($userId, $recordId);
        if ($row === null) throw new HttpException(404, 'ENCRYPTED_RECORD_NOT_FOUND', 'Encrypted record not found');
        return $this->output($row);
    }

    /** @param array<string,mixed> $payload @return array<string,mixed> */
    public function update(AuthContext $auth, string $recordId, array $payload, ?Request $request = null): array
    {
        return $this->writeSingle($auth, 'update', $payload, $recordId, $request);
    }

    /** @param array<string,mixed> $payload @return array<string,mixed> */
    public function delete(AuthContext $auth, string $recordId, array $payload, ?Request $request = null): array
    {
        return $this->writeSingle($auth, 'delete', $payload, $recordId, $request);
    }

    private function writeSingle(AuthContext $auth, string $operation, array $payload, ?string $recordId, ?Request $request): array
    {
        $userId = $this->guard($auth);
        $mutation = $this->prepareMutation($userId, $operation, $payload, $recordId);
        $this->pdo->beginTransaction();
        try {
            $this->records->ensureSyncState($userId);
            [$row, $replayed] = $this->applyMutation($userId, $operation, $mutation);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        if ($replayed) {
            return $this->output($row) + ['idempotent' => true];
        }
        if ($request !== null) {
            $this->auditMutation($request, $auth, 'encrypted_record.' . $operation . 'd', $row);
        }
        return $this->output($row);
    }

    /**
     * Compacted sync: each changed record once, at its latest revision.
     *
     * A sync from cursor 0 is a full snapshot for a client holding no records,
     * so tombstones are omitted from that first page. Later pages and
     * incremental syncs include tombstones, because the client may hold the
     * deleted record.
     *
     * @return array<string,mixed>
     */
    public function sync(AuthContext $auth, mixed $after, mixed $limit): array
    {
        $userId = $this->guard($auth);
        $cursor = $this->cursor($after);
        $pageSize = $this->limit($limit);
        $this->records->ensureSyncState($userId);
        // Read before the page query. Sequences are allocated under a row lock
        // held until commit, so every record at or below this value is
        // already committed and visible to the page query.
        $current = $this->records->currentSyncSequence($userId);
        if ($cursor > $current) throw new HttpException(422, 'ENCRYPTED_SYNC_CURSOR_INVALID', 'Sync cursor is invalid');
        $rows = $this->records->syncAfter($userId, $cursor, $pageSize + 1, $cursor > 0);
        $hasMore = count($rows) > $pageSize;
        if ($hasMore) array_pop($rows);
        $changes = array_map(fn(array $row): array => $this->output($row), $rows);
        $lastSequence = $rows === [] ? $cursor : (int) $rows[array_key_last($rows)]['sync_sequence'];
        // On the final page, advance to the current sequence so the cursor
        // moves past omitted tombstones and superseded revisions.
        $nextCursor = $hasMore ? $lastSequence : max($lastSequence, $current);
        return ['changes' => $changes, 'next_cursor' => (string) $nextCursor, 'has_more' => $hasMore];
    }

    /** Structural all-or-nothing mutation for domain commands. Financial meaning remains client-side. */
    public function batch(AuthContext $auth, array $payload, ?Request $request = null): array
    {
        $userId = $this->guard($auth);
        $batchKey = $this->mutationId($payload['idempotency_key'] ?? null);
        $operations = ['creates' => 'create', 'updates' => 'update', 'tombstones' => 'delete'];
        foreach (array_keys($operations) as $key) {
            if (!is_array($payload[$key] ?? null)) {
                throw new HttpException(422, 'ENCRYPTED_RECORD_PAYLOAD_INVALID', 'Encrypted batch payload is structurally invalid');
            }
            $payload[$key] = array_values($payload[$key]);
        }
        try {
            $requestDigest = hash('sha256', json_encode($this->orderBatchObjectKeys($payload), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        } catch (\JsonException) {
            throw new HttpException(422, 'ENCRYPTED_RECORD_PAYLOAD_INVALID', 'Encrypted batch payload is structurally invalid');
        }

        $this->pdo->beginTransaction();
        try {
            // Claim the key before locking records. The placeholder and final result commit together.
            $claim = $this->pdo->prepare(
                "INSERT INTO encrypted_record_batches (user_id, idempotency_key, request_digest, result_json)
                 VALUES (:user_id, :key, :request_digest, 'null')
                 ON DUPLICATE KEY UPDATE id = id"
            );
            $claim->execute([':user_id' => $userId, ':key' => $batchKey, ':request_digest' => $requestDigest]);
            $marker = $this->pdo->prepare(
                'SELECT id, request_digest, result_json FROM encrypted_record_batches
                 WHERE user_id = :user_id AND idempotency_key = :key FOR UPDATE'
            );
            $marker->execute([':user_id' => $userId, ':key' => $batchKey]);
            $batch = $marker->fetch();
            if ($batch === false) {
                throw new \RuntimeException('Encrypted batch reservation is missing');
            }
            if ($batch['request_digest'] === null) {
                throw new HttpException(409, 'ENCRYPTED_BATCH_IDEMPOTENCY_CONFLICT', 'The original encrypted batch request cannot be verified');
            }
            if (!hash_equals((string) $batch['request_digest'], $requestDigest)) {
                throw new HttpException(409, 'ENCRYPTED_BATCH_IDEMPOTENCY_CONFLICT', 'Batch idempotency key was already used with a different request');
            }
            if ($batch['result_json'] !== 'null') {
                $result = json_decode((string) $batch['result_json'], true, 512, JSON_THROW_ON_ERROR);
                $result['idempotent'] = true;
                $this->pdo->commit();
                return $result;
            }

            $this->records->ensureSyncState($userId);
            $results = [];
            foreach ($operations as $key => $operation) {
                foreach ($payload[$key] as $item) {
                    if (!is_array($item)) {
                        throw new HttpException(422, 'ENCRYPTED_RECORD_PAYLOAD_INVALID', 'Encrypted batch payload is structurally invalid');
                    }
                    $mutation = $this->prepareMutation($userId, $operation, $item);
                    [$row] = $this->applyMutation($userId, $operation, $mutation);
                    $results[] = $this->output($row);
                }
            }
            $result = ['records' => $results, 'idempotent' => false];
            $save = $this->pdo->prepare('UPDATE encrypted_record_batches SET result_json = :result WHERE id = :id');
            $save->execute([':id' => $batch['id'], ':result' => json_encode($result, JSON_THROW_ON_ERROR)]);
            $this->pdo->commit();
            return $result;
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @return array{record_id:string,expected_revision:int|null,envelope:array|null,mutation_id:string,digest:string}
     */
    private function prepareMutation(int $userId, string $operation, array $payload, ?string $recordId = null): array
    {
        $raw = $payload['envelope'] ?? null;
        $expected = null;
        $envelope = null;
        if ($operation === 'create') {
            $envelope = $this->validateEnvelope($raw, $userId, 1);
            $recordId = $envelope['record_id'];
        } else {
            $recordId ??= $operation === 'delete'
                ? ($payload['record_id'] ?? '')
                : (is_array($raw) ? ($raw['record_id'] ?? '') : '');
            $this->validateRecordId(is_string($recordId) ? $recordId : '');
            $expected = $this->expectedRevision($payload['expected_revision'] ?? null);
            if ($operation === 'update') {
                $envelope = $this->validateEnvelope($raw, $userId, $expected + 1, $recordId);
            }
        }
        $mutationId = $this->mutationId($payload['idempotency_key'] ?? null);
        return [
            'record_id' => $recordId,
            'expected_revision' => $expected,
            'envelope' => $envelope,
            'mutation_id' => $mutationId,
            'digest' => $envelope === null
                ? hash('sha256', $recordId . '|' . $expected . '|' . $mutationId)
                : $this->digest($envelope, $mutationId),
        ];
    }

    /** Run inside the caller's transaction. Returns the persisted row and whether it was replayed. */
    private function applyMutation(int $userId, string $operation, array $mutation): array
    {
        $recordId = $mutation['record_id'];
        $expected = $mutation['expected_revision'];
        $row = $this->records->findForUpdate($userId, $recordId);

        if ($row !== null && $this->sameMutation($row, $mutation['mutation_id'], $mutation['digest'])) {
            return [$row, true];
        }
        if ($row !== null && (int) $row['is_deleted'] === 1) {
            throw new HttpException(409, 'ENCRYPTED_RECORD_TOMBSTONED',
                $operation === 'create' ? 'Encrypted record identity cannot be reused' : 'Encrypted record is deleted');
        }
        if ($operation === 'create') {
            if ($row !== null) {
                throw new HttpException(409, 'ENCRYPTED_RECORD_ALREADY_EXISTS', 'Encrypted record already exists');
            }
        } elseif ($row === null) {
            throw new HttpException(404, 'ENCRYPTED_RECORD_NOT_FOUND', 'Encrypted record not found');
        } elseif ((int) $row['record_revision'] !== $expected) {
            throw new HttpException(409, 'ENCRYPTED_RECORD_REVISION_CONFLICT', 'Encrypted record revision conflict', [
                ['field' => 'current_revision', 'message' => (string) $row['record_revision']],
            ]);
        }

        $data = $mutation['envelope'] ?? [
            'vault_id' => (string) $row['vault_id'],
            'record_id' => $recordId,
            'envelope_version' => (int) $row['envelope_version'],
            'record_revision' => $expected + 1,
            'iv' => null,
            'ciphertext' => null,
        ];
        $data['is_deleted'] = $operation === 'delete' ? 1 : 0;
        $data['sync_sequence'] = $this->records->nextSyncSequence($userId);
        $data['mutation_id'] = $mutation['mutation_id'];
        $data['digest'] = $mutation['digest'];

        if ($operation === 'create') {
            try {
                $this->records->insert($userId, $data);
            } catch (PDOException $e) {
                if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                    throw new HttpException(409, 'ENCRYPTED_RECORD_ALREADY_EXISTS', 'Encrypted record already exists');
                }
                throw $e;
            }
        } elseif ($operation === 'update') {
            $this->records->update($userId, $recordId, $data);
        } else {
            $this->records->tombstone($userId, $recordId, $data);
        }

        return [$this->records->findForUpdate($userId, $recordId) ?? $data, false];
    }

    /** Object key order is immaterial. Mutation lists retain their original order. */
    private function orderBatchObjectKeys(array $value): array
    {
        if (!array_is_list($value)) {
            ksort($value, SORT_STRING);
        }
        foreach ($value as $key => $member) {
            if (is_array($member)) {
                $value[$key] = $this->orderBatchObjectKeys($member);
            }
        }
        return $value;
    }

    private function guard(AuthContext $auth): int
    {
        $userId = $auth->userId();
        $state = $this->states->get($userId);
        if ($state === FinancialPrivacyState::VAULT_SETUP_REQUIRED) {
            throw new HttpException(409, 'PRIVACY_STATE_CONFLICT', 'Encrypted financial authority is not enabled for this account');
        }
        if ($this->vaults->findByUser($userId) === null) throw new HttpException(404, 'VAULT_NOT_INITIALIZED', 'Vault is not initialized');
        return $userId;
    }

    /** @return array<string,mixed> */
    private function validateEnvelope(mixed $value, int $userId, int $revision, ?string $recordId = null): array
    {
        if (!is_array($value)) throw new HttpException(422, 'ENCRYPTED_RECORD_PAYLOAD_INVALID', 'Encrypted record payload is structurally invalid');
        $vault = $this->vaults->findByUser($userId);
        $vaultId = (string) ($value['vault_id'] ?? '');
        $givenRecordId = $value['record_id'] ?? null;
        if ($vault === null || $vaultId !== (string) $vault['vault_id'] || !is_string($givenRecordId)) throw new HttpException(422, 'ENCRYPTED_RECORD_PAYLOAD_INVALID', 'Encrypted record payload is structurally invalid');
        $this->validateRecordId($givenRecordId);
        if ($recordId !== null && $givenRecordId !== $recordId) throw new HttpException(422, 'ENCRYPTED_RECORD_PAYLOAD_INVALID', 'Encrypted record payload is structurally invalid');
        if ((int) ($value['envelope_version'] ?? 0) !== 1 || (int) ($value['record_revision'] ?? 0) !== $revision) {
            if ((int) ($value['envelope_version'] ?? 0) !== 1) throw new HttpException(422, 'ENCRYPTED_RECORD_VERSION_UNSUPPORTED', 'Encrypted record envelope version is unsupported');
            throw new HttpException(422, 'ENCRYPTED_RECORD_PAYLOAD_INVALID', 'Encrypted record payload is structurally invalid');
        }
        $iv = $this->decode($value['iv'] ?? null, 12, 12);
        $ciphertext = $this->decode($value['ciphertext'] ?? null, 16, self::MAX_CIPHERTEXT_BYTES);
        return ['vault_id' => $vaultId, 'record_id' => $givenRecordId, 'envelope_version' => 1, 'record_revision' => $revision, 'iv' => $iv, 'ciphertext' => $ciphertext];
    }

    private function validateRecordId(string $recordId): void { if (preg_match('/^(?:rec_[A-Za-z0-9_-]{8,90}|mig:[A-Za-z0-9_:-]{1,90})$/', $recordId) !== 1) throw new HttpException(422, 'ENCRYPTED_RECORD_PAYLOAD_INVALID', 'Encrypted record payload is structurally invalid'); }
    private function expectedRevision(mixed $value): int
    {
        $revision = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => PHP_INT_MAX - 1]]);
        if ($revision === false) {
            throw new HttpException(422, 'ENCRYPTED_RECORD_PAYLOAD_INVALID', 'Encrypted record payload is structurally invalid');
        }
        return $revision;
    }

    private function mutationId(mixed $value): string { if (!is_string($value) || preg_match('/^[A-Za-z0-9_-]{12,128}$/', $value) !== 1) throw new HttpException(422, 'ENCRYPTED_RECORD_PAYLOAD_INVALID', 'Encrypted record payload is structurally invalid'); return $value; }
    private function cursor(mixed $value): int
    {
        if ($value === null || $value === '') {
            return 0;
        }
        if (!is_string($value) || preg_match('/^(0|[1-9][0-9]{0,18})$/D', $value) !== 1
            || ($cursor = filter_var($value, FILTER_VALIDATE_INT)) === false) {
            throw new HttpException(422, 'ENCRYPTED_SYNC_CURSOR_INVALID', 'Sync cursor is invalid');
        }
        return $cursor;
    }

    private function limit(mixed $value): int { if ($value === null || $value === '') return 50; $limit = filter_var($value, FILTER_VALIDATE_INT); if ($limit === false || $limit < 1 || $limit > self::MAX_SYNC_LIMIT) throw new HttpException(422, 'ENCRYPTED_SYNC_CURSOR_INVALID', 'Sync limit is invalid'); return (int) $limit; }
    private function decode(mixed $value, int $min, int $max): string { if (!is_string($value) || $value === '' || preg_match('/^[A-Za-z0-9_-]+$/', $value) !== 1) throw new HttpException(422, 'ENCRYPTED_RECORD_PAYLOAD_INVALID', 'Encrypted record payload is structurally invalid'); $normalized = strtr($value, '-_', '+/'); $padding = strlen($normalized) % 4; if ($padding) $normalized .= str_repeat('=', 4 - $padding); $decoded = base64_decode($normalized, true); if ($decoded === false || strlen($decoded) < $min || strlen($decoded) > $max) throw new HttpException(422, 'ENCRYPTED_RECORD_PAYLOAD_INVALID', 'Encrypted record payload is structurally invalid'); return $decoded; }
    private function digest(array $envelope, string $mutationId): string { return hash('sha256', $envelope['vault_id'] . '|' . $envelope['record_id'] . '|' . $envelope['record_revision'] . '|' . $envelope['iv'] . '|' . $envelope['ciphertext'] . '|' . $mutationId); }
    private function sameMutation(array $row, string $mutationId, string $digest): bool { return hash_equals((string) $row['last_mutation_id'], $mutationId) && hash_equals((string) $row['last_mutation_digest'], $digest); }
    /** @return array<string,mixed> */
    private function output(array $row): array { $out = ['vault_id' => (string) $row['vault_id'], 'record_id' => (string) $row['record_id'], 'envelope_version' => (int) $row['envelope_version'], 'record_revision' => (int) $row['record_revision'], 'sync_sequence' => (string) $row['sync_sequence'], 'deleted' => (bool) $row['is_deleted']]; if (!$out['deleted']) { $out['iv'] = rtrim(strtr(base64_encode((string) $row['iv']), '+/', '-_'), '='); $out['ciphertext'] = rtrim(strtr(base64_encode((string) $row['ciphertext']), '+/', '-_'), '='); } return $out; }
    private function auditMutation(Request $request, AuthContext $auth, string $action, array $row): void
    {
        $metadata = [
            'encryption_version' => (int) $row['envelope_version'],
            'revision' => (int) $row['record_revision'],
            'resource_id' => (string) $row['record_id'],
            'sync_sequence' => (int) $row['sync_sequence'],
            'result' => 'accepted',
        ];
        $this->audit->record(
            $request,
            $auth->userId(),
            $auth->authType,
            $action,
            'encrypted_record',
            (string) $row['record_id'],
            $metadata
        );
    }
}
