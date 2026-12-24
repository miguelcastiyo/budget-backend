<?php

declare(strict_types=1);

namespace App\Auth;

use PDO;

/** Storage for passkey sign-in credentials and their single-use ceremony challenges. */
final class PasskeyRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return list<array<string,mixed>> */
    public function listForUser(int $userId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM passkey_credentials WHERE user_id = :user_id ORDER BY id ASC');
        $stmt->execute([':user_id' => $userId]);
        return $stmt->fetchAll() ?: [];
    }

    public function countForUser(int $userId): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM passkey_credentials WHERE user_id = :user_id');
        $stmt->execute([':user_id' => $userId]);
        return (int) $stmt->fetchColumn();
    }

    /** The user's existing WebAuthn user handle, so all of a user's passkeys share one. */
    public function userHandleForUser(int $userId): ?string
    {
        $stmt = $this->pdo->prepare('SELECT user_handle FROM passkey_credentials WHERE user_id = :user_id ORDER BY id ASC LIMIT 1');
        $stmt->execute([':user_id' => $userId]);
        $value = $stmt->fetchColumn();
        return is_string($value) ? $value : null;
    }

    public function findByCredentialId(string $credentialId, bool $forUpdate = false): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM passkey_credentials WHERE credential_id = :credential_id LIMIT 1' . ($forUpdate ? ' FOR UPDATE' : ''));
        $stmt->bindValue(':credential_id', $credentialId, PDO::PARAM_LOB);
        $stmt->execute();
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    public function credentialExists(string $credentialId): bool
    {
        return $this->findByCredentialId($credentialId) !== null;
    }

    /** @param array{passkey_id:string,user_id:int,credential_id:string,credential_record:string,signature_counter:int,user_handle:string,name:string,backup_eligible:bool,backed_up:bool} $data */
    public function insert(array $data): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO passkey_credentials (passkey_id, user_id, credential_id, credential_record, signature_counter, user_handle, name, backup_eligible, backed_up, created_at)
             VALUES (:passkey_id, :user_id, :credential_id, :credential_record, :signature_counter, :user_handle, :name, :backup_eligible, :backed_up, UTC_TIMESTAMP())'
        );
        $stmt->bindValue(':passkey_id', $data['passkey_id']);
        $stmt->bindValue(':user_id', $data['user_id'], PDO::PARAM_INT);
        $stmt->bindValue(':credential_id', $data['credential_id'], PDO::PARAM_LOB);
        $stmt->bindValue(':credential_record', $data['credential_record']);
        $stmt->bindValue(':signature_counter', $data['signature_counter'], PDO::PARAM_INT);
        $stmt->bindValue(':user_handle', $data['user_handle'], PDO::PARAM_LOB);
        $stmt->bindValue(':name', $data['name']);
        $stmt->bindValue(':backup_eligible', $data['backup_eligible'] ? 1 : 0, PDO::PARAM_INT);
        $stmt->bindValue(':backed_up', $data['backed_up'] ? 1 : 0, PDO::PARAM_INT);
        $stmt->execute();
    }

    public function recordUse(string $passkeyId, string $credentialRecord, int $counter, bool $backedUp): void
    {
        $stmt = $this->pdo->prepare('UPDATE passkey_credentials SET credential_record = :record, signature_counter = :counter, backed_up = :backed_up, last_used_at = UTC_TIMESTAMP() WHERE passkey_id = :passkey_id');
        $stmt->bindValue(':record', $credentialRecord);
        $stmt->bindValue(':counter', $counter, PDO::PARAM_INT);
        $stmt->bindValue(':backed_up', $backedUp ? 1 : 0, PDO::PARAM_INT);
        $stmt->bindValue(':passkey_id', $passkeyId);
        $stmt->execute();
    }

    public function delete(int $userId, string $passkeyId): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM passkey_credentials WHERE user_id = :user_id AND passkey_id = :passkey_id');
        $stmt->execute([':user_id' => $userId, ':passkey_id' => $passkeyId]);
        return $stmt->rowCount() === 1;
    }

    public function createChallenge(string $challengeId, string $purpose, ?int $userId, ?string $sessionId, string $challenge, string $optionsJson, string $expiresAt): void
    {
        // Opportunistic cleanup keeps the unauthenticated sign-in table small.
        $this->pdo->exec('DELETE FROM passkey_challenges WHERE expires_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR) LIMIT 500');

        $stmt = $this->pdo->prepare(
            'INSERT INTO passkey_challenges (challenge_id, purpose, user_id, session_id, challenge, options_json, expires_at, created_at)
             VALUES (:challenge_id, :purpose, :user_id, :session_id, :challenge, :options_json, :expires_at, UTC_TIMESTAMP())'
        );
        $stmt->bindValue(':challenge_id', $challengeId);
        $stmt->bindValue(':purpose', $purpose);
        $stmt->bindValue(':user_id', $userId, $userId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':session_id', $sessionId, $sessionId === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':challenge', $challenge, PDO::PARAM_LOB);
        $stmt->bindValue(':options_json', $optionsJson);
        $stmt->bindValue(':expires_at', $expiresAt);
        $stmt->execute();
    }

    /**
     * Atomically marks a live challenge used and returns it; null when it is
     * unknown, expired, already used, or bound to another user/session/purpose.
     */
    public function consumeChallenge(string $challengeId, string $purpose, ?int $userId, ?string $sessionId): ?array
    {
        $sql = 'UPDATE passkey_challenges SET consumed_at = UTC_TIMESTAMP()
                WHERE challenge_id = :challenge_id AND purpose = :purpose AND consumed_at IS NULL AND expires_at > UTC_TIMESTAMP()';
        $params = [':challenge_id' => $challengeId, ':purpose' => $purpose];
        if ($userId === null) {
            $sql .= ' AND user_id IS NULL AND session_id IS NULL';
        } else {
            $sql .= ' AND user_id = :user_id AND session_id = :session_id';
            $params[':user_id'] = $userId;
            $params[':session_id'] = (string) $sessionId;
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        if ($stmt->rowCount() !== 1) {
            return null;
        }

        $lookup = $this->pdo->prepare('SELECT * FROM passkey_challenges WHERE challenge_id = :challenge_id LIMIT 1');
        $lookup->execute([':challenge_id' => $challengeId]);
        $row = $lookup->fetch();
        return is_array($row) ? $row : null;
    }
}
