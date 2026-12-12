<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Auth\PasswordCredentialRepository;
use App\Auth\PasswordPolicy;
use App\Core\Config;
use App\Http\HttpException;
use App\Http\Request;
use App\Http\Response;
use App\Mail\PasswordResetEmailTemplate;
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
            'message' => 'If a password account exists for that email, a reset link has been sent.',
        ], 202);

        $lookup = $this->pdo->prepare('SELECT id, email FROM users WHERE email = :email AND is_active = 1 LIMIT 1');
        $lookup->execute([':email' => $email]);
        $user = $lookup->fetch();

        if ($user && !$this->passwords->findForUser((int) $user['id'])) $user = false;

        if (!$user) {
            return $genericResponse;
        }

        $requestId = Str::randomId('prr');
        $resetToken = Str::randomHex(24);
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

            $cancelPending = $this->pdo->prepare(
                "UPDATE password_reset_requests SET status = 'cancelled' WHERE user_id = :user_id AND status = 'pending'"
            );
            $cancelPending->execute([':user_id' => $user['id']]);

            $insert = $this->pdo->prepare(
                "INSERT INTO password_reset_requests (request_id, user_id, reset_token_hash, status, expires_at) VALUES (:request_id, :user_id, :reset_token_hash, 'pending', :expires_at)"
            );
            $insert->execute([
                ':request_id' => $requestId,
                ':user_id' => $user['id'],
                ':reset_token_hash' => $resetTokenHash,
                ':expires_at' => $expiresAt,
            ]);

            $this->sendPasswordResetEmail(
                toEmail: (string) $lockedUser['email'],
                resetToken: $resetToken,
                expiresAt: $expiresAt,
                displayName: (string) $lockedUser['display_name']
            );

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

    private function sendPasswordResetEmail(string $toEmail, string $resetToken, string $expiresAt, string $displayName): void
    {
        $appUrl = rtrim((string) $this->config->get('APP_URL', 'http://localhost:8000'), '/');
        $resetUrl = $appUrl . '/password-reset/' . rawurlencode($resetToken);

        $this->mailer->send(
            $toEmail,
            PasswordResetEmailTemplate::SUBJECT,
            PasswordResetEmailTemplate::text($resetUrl, $expiresAt, $displayName),
            PasswordResetEmailTemplate::html($resetUrl, $expiresAt, $displayName)
        );
    }
}
