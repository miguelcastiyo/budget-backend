<?php

declare(strict_types=1);

namespace App\Auth;

use App\Http\HttpException;
use App\Privacy\RecentAuthGuard;
use PDO;
use Throwable;

final class SessionTransaction
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function run(callable $operation): mixed
    {
        if ($this->pdo->inTransaction()) {
            return $operation();
        }
        $this->pdo->beginTransaction();
        try {
            $result = $operation();
            $this->pdo->commit();
            return $result;
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        }
    }

    public function lockAccount(int $userId): void
    {
        $account = $this->pdo->prepare('SELECT is_active FROM users WHERE id = :id FOR UPDATE');
        $account->execute([':id' => $userId]);
        if ((int) $account->fetchColumn() !== 1) {
            throw new HttpException(401, 'UNAUTHENTICATED', 'Account is unavailable');
        }
    }

    /** Call inside a transaction. Lock the account first when the operation also mutates account state. */
    public function lockSession(AuthContext $auth): array
    {
        $session = $this->pdo->prepare(
            'SELECT session_secret_hash, last_seen_at, revoked_at,
                    expires_at AS session_expires_at, created_at AS session_created_at,
                    last_authenticated_at AS session_last_authenticated_at, recent_auth_token_hash, recent_auth_expires_at
             FROM user_sessions WHERE session_id = :session_id AND user_id = :user_id FOR UPDATE'
        );
        $session->execute([':session_id' => $auth->sessionId, ':user_id' => $auth->userId()]);
        $row = $session->fetch();
        $now = (string) $this->pdo->query('SELECT UTC_TIMESTAMP()')->fetchColumn();
        if (!$row || $row['revoked_at'] !== null || $row['session_expires_at'] <= $now
            || $auth->secretHash === null || !hash_equals((string) $row['session_secret_hash'], $auth->secretHash)) {
            throw new HttpException(401, 'UNAUTHENTICATED', 'Session is invalid or expired');
        }
        return $row;
    }

    public function withRecentAuth(AuthContext $auth, RecentAuthGuard $guard, callable $operation): mixed
    {
        return $this->run(function () use ($auth, $guard, $operation): mixed {
            $this->lockAccount($auth->userId());
            $state = $this->lockSession($auth);
            unset($state['session_secret_hash']);
            $guard->requireRecentInteractiveSession(new AuthContext(
                $state + $auth->user, $auth->authType, $auth->sessionId, $auth->sessionSource,
                $auth->deviceId, $auth->secretHash, $auth->recentAuthHash
            ));
            return $operation();
        });
    }
}
