<?php

declare(strict_types=1);

namespace App\Privacy;

use PDO;

final class QuickUnlockRepository
{
    public function hasDevice(int $userId, string $deviceId): bool
    {
        // Revoked credentials also identify devices for removal retries.
        $statement = $this->pdo->prepare('SELECT 1 FROM vault_quick_unlock_credentials WHERE user_id = :user_id AND device_id = :device_id LIMIT 1');
        $statement->execute([':user_id' => $userId, ':device_id' => $deviceId]);
        return $statement->fetchColumn() !== false;
    }

    public function __construct(private readonly PDO $pdo) {}
    public function createChallenge(int $userId, string $sessionId, string $purpose, string $challenge, string $options, string $expiresAt): int
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO webauthn_challenges (user_id, session_id, purpose, challenge, options_json, expires_at)
             VALUES (:user_id, :session_id, :purpose, :challenge, :options, :expires_at)'
        );
        $statement->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $statement->bindValue(':session_id', $sessionId);
        $statement->bindValue(':purpose', $purpose);
        $statement->bindValue(':challenge', $challenge, PDO::PARAM_LOB);
        $statement->bindValue(':options', $options);
        $statement->bindValue(':expires_at', $expiresAt);
        $statement->execute();
        return (int) $this->pdo->lastInsertId();
    }

    public function consumeChallenge(int $id, int $userId, string $sessionId, string $purpose): ?string
    {
        $statement = $this->pdo->prepare(
            'UPDATE webauthn_challenges SET consumed_at = UTC_TIMESTAMP()
             WHERE id = :id AND user_id = :user_id AND session_id = :session_id AND purpose = :purpose
               AND consumed_at IS NULL AND expires_at > UTC_TIMESTAMP()'
        );
        $statement->execute([':id' => $id, ':user_id' => $userId, ':session_id' => $sessionId, ':purpose' => $purpose]);
        if ($statement->rowCount() !== 1) {
            return null;
        }
        $options = $this->pdo->prepare('SELECT options_json FROM webauthn_challenges WHERE id = :id');
        $options->execute([':id' => $id]);
        $json = $options->fetchColumn();
        return $json === false ? null : (string) $json;
    }

    public function activeForDevice(int $userId,string $deviceId):array { $s=$this->pdo->prepare('SELECT * FROM vault_quick_unlock_credentials WHERE user_id=:u AND device_id=:d AND status IN ("active","pending") ORDER BY id ASC');$s->execute([':u'=>$userId,':d'=>$deviceId]);return$s->fetchAll()?:[]; }
    /** Load the latest credential state inside the assertion transaction. */
    public function lockActiveCredential(int $userId, string $deviceId, string $credentialId): ?array
    {
        $statement = $this->pdo->prepare(
            "SELECT * FROM vault_quick_unlock_credentials
             WHERE user_id = :user_id AND device_id = :device_id AND credential_id = :credential_id
               AND status IN ('active', 'pending') FOR UPDATE"
        );
        $statement->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $statement->bindValue(':device_id', $deviceId);
        $statement->bindValue(':credential_id', $credentialId, PDO::PARAM_LOB);
        $statement->execute();
        $row = $statement->fetch();
        return $row === false ? null : $row;
    }
    public function insertCredential(array $d):void { $s=$this->pdo->prepare('INSERT INTO vault_quick_unlock_credentials (quick_unlock_id,user_id,device_id,credential_id,credential_record,signature_counter,quick_unlock_profile_version,prf_input,wrapped_vault_key,status,activated_at) VALUES (:q,:u,:d,:c,:r,:n,1,:p,:w,:st,IF(:st2="active",UTC_TIMESTAMP(),NULL))');$s->bindValue(':q',$d['quick_unlock_id']);$s->bindValue(':u',$d['user_id'],PDO::PARAM_INT);$s->bindValue(':d',$d['device_id']);$s->bindValue(':c',$d['credential_id'],PDO::PARAM_LOB);$s->bindValue(':r',$d['credential_record']);$s->bindValue(':n',$d['signature_counter'],PDO::PARAM_INT);$s->bindValue(':p',$d['prf_input'],PDO::PARAM_LOB);$s->bindValue(':w',$d['wrapped_vault_key'],PDO::PARAM_LOB);$s->bindValue(':st',$d['status']);$s->bindValue(':st2',$d['status']);$s->execute(); }
    public function updateAssertion(string $id,string $record,int $counter):void { $s=$this->pdo->prepare('UPDATE vault_quick_unlock_credentials SET credential_record=:r,signature_counter=:n,last_used_at=UTC_TIMESTAMP() WHERE quick_unlock_id=:q AND status="active"');$s->execute([':r'=>$record,':n'=>$counter,':q'=>$id]); }
    public function activate(string $id,string $wrapped,string $record,int $counter):void { $s=$this->pdo->prepare('UPDATE vault_quick_unlock_credentials SET status="active",wrapped_vault_key=:w,credential_record=:r,signature_counter=:n,activated_at=UTC_TIMESTAMP(),last_used_at=UTC_TIMESTAMP() WHERE quick_unlock_id=:q AND status="pending"');$s->bindValue(':w',$wrapped,PDO::PARAM_LOB);$s->bindValue(':r',$record);$s->bindValue(':n',$counter,PDO::PARAM_INT);$s->bindValue(':q',$id);$s->execute(); }
    public function revoke(int $userId,string $id):bool { $s=$this->pdo->prepare('UPDATE vault_quick_unlock_credentials SET status="revoked",revoked_at=UTC_TIMESTAMP() WHERE user_id=:u AND quick_unlock_id=:q AND status IN ("active","pending")');$s->execute([':u'=>$userId,':q'=>$id]);return$s->rowCount()===1; }
    public function revokeByDevice(int $userId, string $deviceId, ?string $exceptCredential = null): int
    {
        $sql = "UPDATE vault_quick_unlock_credentials SET status = 'revoked', revoked_at = UTC_TIMESTAMP()
                WHERE user_id = :user_id AND device_id = :device_id AND status IN ('active', 'pending')";
        $params = [':user_id' => $userId, ':device_id' => $deviceId];
        if ($exceptCredential !== null) {
            $sql .= ' AND quick_unlock_id <> :except_credential';
            $params[':except_credential'] = $exceptCredential;
        }
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);
        return $statement->rowCount();
    }
}
