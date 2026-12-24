<?php

declare(strict_types=1);

namespace App\Privacy;

use App\Auth\SessionTransaction;
use App\Http\HttpException;
use PDO;

final class FinancialPrivacyStateService
{
    /** @var array<string, list<string>> */
    private const TRANSITIONS = [
        'vault_setup_required' => ['encrypted'],
        'encrypted' => [],
    ];

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function get(int $userId): FinancialPrivacyState
    {
        $stmt = $this->pdo->prepare('SELECT financial_privacy_state FROM users WHERE id = :user_id LIMIT 1');
        $stmt->execute([':user_id' => $userId]);
        $value = $stmt->fetchColumn();
        if ($value === false) {
            throw new HttpException(404, 'USER_NOT_FOUND', 'User not found');
        }

        return FinancialPrivacyState::fromDatabase($value);
    }

    public function requireEncryptedAuthority(int $userId): void
    {
        if ($this->get($userId) !== FinancialPrivacyState::ENCRYPTED) {
            throw new HttpException(409, 'PRIVACY_STATE_CONFLICT', 'Encrypted financial authority is not enabled for this account');
        }
    }

    public function transition(int $userId, FinancialPrivacyState $to): FinancialPrivacyState
    {
        return (new SessionTransaction($this->pdo))->run(function () use ($userId, $to): FinancialPrivacyState {
            $stmt = $this->pdo->prepare('SELECT financial_privacy_state FROM users WHERE id = :user_id FOR UPDATE');
            $stmt->execute([':user_id' => $userId]);
            $value = $stmt->fetchColumn();
            if ($value === false) {
                throw new HttpException(404, 'USER_NOT_FOUND', 'User not found');
            }
            $from = FinancialPrivacyState::fromDatabase($value);
            if (!in_array($to->value, self::TRANSITIONS[$from->value], true)) {
                throw new HttpException(409, 'PRIVACY_STATE_CONFLICT', 'Financial privacy state transition is not allowed');
            }
            $update = $this->pdo->prepare('UPDATE users SET financial_privacy_state = :to_state WHERE id = :user_id');
            $update->execute([':to_state' => $to->value, ':user_id' => $userId]);
            return $to;
        });
    }
}
