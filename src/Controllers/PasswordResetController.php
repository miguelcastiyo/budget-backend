<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Auth\PasswordCredentialRepository;
use App\Auth\PasswordPolicy;
use App\Core\Config;
use App\Http\HttpException;
use App\Http\Request;
use App\Http\Response;
use App\Mail\PasswordResetDelivery;
use App\Mail\Mailer;
use App\Security\AuditLogger;
use App\Support\Str;
use PDO;

final class PasswordResetController
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly Mailer $mailer,
        private readonly Config $config,
        private readonly AuditLogger $audit,
        private readonly PasswordCredentialRepository $passwords
    ) {
    }

    public function request(Request $request): Response
    {
        $payload = $request->json();
        $email = strtolower(trim((string) ($payload['email'] ?? '')));

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Request validation failed', [
                ['field' => 'email', 'message' => 'must be a valid email'],
            ]);
        }

        $genericResponse = Response::json([
            'status' => 'accepted',
            'message' => 'If a password account exists for that email, a reset link will be sent shortly.',
        ], 202);
        $delivery = new PasswordResetDelivery($this->pdo, $this->config, $this->mailer);

        $lookup = $this->pdo->prepare('SELECT id, email FROM users WHERE email = :email AND is_active = 1 LIMIT 1');
        $lookup->execute([':email' => $email]);
        $user = $lookup->fetch();

        if ($user && !$this->passwords->findForUser((int) $user['id'])) $user = false;

        if (!$user) {
            return $genericResponse;
        }

        $requestId = Str::randomId('prr');
        $queuedToken = $delivery->queuedToken($requestId);
        $resetToken = $queuedToken ?? Str::randomHex(24);
        $resetTokenHash = Str::hashSha256($resetToken);
        $ttlMinutes = max(1, $this->config->getInt('PASSWORD_RESET_TOKEN_TTL_MINUTES', 30));
        $expiresAt = gmdate('Y-m-d H:i:s', time() + ($ttlMinutes * 60));

        $this->pdo->beginTransaction();
        try {
            $lockedUser = $this->lockActivePasswordUser((int) $user['id']);
            if (!$lockedUser || $lockedUser['email'] !== $user['email']) {
                $this->pdo->rollBack();
                return $genericResponse;
            }

            $this->passwords->cancelPendingResets((int) $user['id']);

            $insert = $this->pdo->prepare(
                "INSERT INTO password_reset_requests (request_id, user_id, reset_token_hash, status, expires_at, delivery_after)
                 VALUES (:request_id, :user_id, :reset_token_hash, 'pending', :expires_at,
                         IF(:queued = 1, UTC_TIMESTAMP(), NULL))"
            );
            $insert->execute([
                ':request_id' => $requestId,
                ':user_id' => $user['id'],
                ':reset_token_hash' => $resetTokenHash,
                ':expires_at' => $expiresAt,
                ':queued' => (int) ($queuedToken !== null),
            ]);

            $this->audit->record(
                $request,
                null,
                'system',
                'profile.password_reset_requested',
                'user',
                (string) $user['id'],
                [
                    'email' => (string) $user['email'],
                    'reset_request_id' => $requestId,
                    'expires_at' => $expiresAt,
                ]
            );

            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        if ($queuedToken === null) {
            try {
                $delivery->send((string) $lockedUser['email'], $resetToken, $expiresAt, (string) $lockedUser['display_name']);
            } catch (\RuntimeException $error) {
                error_log('Password reset email delivery failed (' . $error::class . ')');
            }
        }

        return $genericResponse;
    }

    public function confirm(Request $request): Response
    {
        $payload = $request->json();
        $resetToken = trim((string) ($payload['reset_token'] ?? ''));
        $password = (string) ($payload['password'] ?? '');

        if ($resetToken === '') {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Request validation failed', [
                ['field' => 'reset_token', 'message' => 'is required'],
            ]);
        }

        PasswordPolicy::assertAcceptable($password);
        $stmt = $this->pdo->prepare(
            "SELECT id, request_id, user_id
             FROM password_reset_requests
             WHERE reset_token_hash = :reset_token_hash AND status = 'pending' AND expires_at > UTC_TIMESTAMP()
             LIMIT 1"
        );
        $stmt->execute([':reset_token_hash' => Str::hashSha256($resetToken)]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Password reset link is invalid or expired');
        }
        $userId = (int) $row['user_id'];
        $passwordHash = PasswordPolicy::hash($password);

        $this->pdo->beginTransaction();
        try {
            $user = $this->lockActivePasswordUser($userId);
            if (!$user) {
                throw new HttpException(422, 'VALIDATION_ERROR', 'Password reset link is invalid or expired');
            }

            $markUsed = $this->pdo->prepare(
                "UPDATE password_reset_requests
                 SET status = 'used', used_at = UTC_TIMESTAMP()
                 WHERE id = :id AND status = 'pending' AND expires_at > UTC_TIMESTAMP()"
            );
            $markUsed->execute([':id' => $row['id']]);
            if ($markUsed->rowCount() !== 1) {
                throw new HttpException(422, 'VALIDATION_ERROR', 'Password reset link is invalid or expired');
            }

            $this->passwords->updateHash($userId, $passwordHash);
            $revokeSessions = $this->pdo->prepare('UPDATE user_sessions SET revoked_at = UTC_TIMESTAMP() WHERE user_id = :user_id AND revoked_at IS NULL');
            $revokeSessions->execute([':user_id' => $userId]);

            $this->audit->record(
                $request,
                $userId,
                'system',
                'profile.password_reset_completed',
                'user',
                (string) $userId,
                [
                    'email' => (string) $user['email'],
                    'reset_request_id' => (string) $row['request_id'],
                    'sessions_revoked' => $revokeSessions->rowCount(),
                ]
            );

            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return Response::json([
            'status' => 'completed',
            'message' => 'Password has been reset. Sign in with your new password.',
        ]);
    }

    /** Serialize reset issuance and confirmation on the account row before touching reset requests. */
    private function lockActivePasswordUser(int $userId): array|false
    {
        $stmt = $this->pdo->prepare(
            'SELECT u.email, u.display_name FROM users u
             WHERE u.id = :id AND u.is_active = 1
             AND EXISTS (SELECT 1 FROM password_credentials pc WHERE pc.user_id = u.id)
             FOR UPDATE'
        );
        $stmt->execute([':id' => $userId]);
        return $stmt->fetch();
    }
}
