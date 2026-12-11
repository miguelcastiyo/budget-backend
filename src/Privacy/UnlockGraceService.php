<?php

declare(strict_types=1);

namespace App\Privacy;

use App\Auth\AuthContext;
use App\Core\Config;
use App\Http\HttpException;
use App\Http\Request;
use App\Security\AuditLogger;
use App\Support\Str;
use Throwable;

/**
 * Vault unlock grace: lets a client reopen its Vault after a page reload
 * (common on iOS, which discards backgrounded web apps) without re-running
 * Quick Unlock, for a short server-enforced window.
 *
 * Split key: the server issues a random grace_key bound to the session; the
 * client wraps its vault key with it, keeps only the wrapped copy on the device
 * and discards grace_key. Redeeming returns grace_key only while the session is
 * live, the client was active within the idle timeout, and the grace is within
 * its maximum age. Neither half alone can recover the vault key, and the
 * server never sees the wrapped copy.
 */
final class UnlockGraceService
{
    public const UNAVAILABLE = 'UNLOCK_GRACE_UNAVAILABLE';

    public function __construct(
        private readonly Config $config,
        private readonly FinancialPrivacyStateService $states,
        private readonly VaultRepository $vaults,
        private readonly UnlockGraceRepository $repository,
        private readonly AuditLogger $audit
    ) {
    }

    /** @return array{grace_id:string,grace_key:string,idle_timeout_seconds:int,expires_at:string} */
    public function create(AuthContext $auth, Request $request): array
    {
        [$userId, $sessionId] = $this->guard($auth);
        $this->repository->purgeExpiredForUser($userId, $this->idleSeconds(), $this->maxAgeSeconds());
        $graceId = Str::randomId('grace');
        $graceKey = random_bytes(32);
        $this->repository->replaceForSession($userId, $sessionId, (string) ($auth->deviceId ?: $sessionId), $graceId, $graceKey);
        $grace = $this->repository->findValid($userId, $sessionId, $graceId, $this->idleSeconds(), $this->maxAgeSeconds());
        if ($grace === null) throw new HttpException(404, self::UNAVAILABLE, 'Unlock grace is not available');
        $this->recordAudit($request, $auth, 'vault.unlock_grace.created', $grace);
        return $this->response($grace);
    }

    /** @return array{grace_id:string,grace_key:string,idle_timeout_seconds:int,expires_at:string} */
    public function redeem(AuthContext $auth, Request $request, string $graceId): array
    {
        [$userId, $sessionId] = $this->guard($auth);
        $grace = $this->validOrForget($userId, $sessionId, $graceId);
        $this->repository->touch($graceId);
        $grace = $this->repository->findValid($userId, $sessionId, $graceId, $this->idleSeconds(), $this->maxAgeSeconds()) ?? $grace;
        $this->recordAudit($request, $auth, 'vault.unlock_grace.redeemed', $grace);
        return $this->response($grace);
    }

    /** Records that the client is in use, restarting the idle timeout. */
    public function activity(AuthContext $auth, string $graceId): void
    {
        [$userId, $sessionId] = $this->guard($auth);
        $this->validOrForget($userId, $sessionId, $graceId);
        $this->repository->touch($graceId);
    }

    /** "Lock now": forget this session's grace. Idempotent. */
    public function revoke(AuthContext $auth, Request $request): void
    {
        if ($auth->authType !== 'session' || $auth->sessionId === null) throw new HttpException(403, 'SESSION_REQUIRED', 'Interactive session required');
        if ($this->repository->deleteForSession($auth->userId(), $auth->sessionId) > 0) {
            try {
                $this->audit->record(
                    $request,
                    $auth->userId(),
                    $auth->authType,
                    'vault.unlock_grace.revoked',
                    'vault_unlock_grace',
                    null,
                    ['result' => 'revoked']
                );
            } catch (Throwable) { /* the revocation is already committed */ }
        }
    }

    /** @return array{0:int,1:string} user id and session id */
    private function guard(AuthContext $auth): array
    {
        if ($auth->authType !== 'session' || $auth->sessionId === null) throw new HttpException(403, 'SESSION_REQUIRED', 'Interactive session required');
        if (!$this->enabled()) throw new HttpException(404, self::UNAVAILABLE, 'Unlock grace is not available');
        $userId = $auth->userId();
        $this->states->requireEncryptedAuthority($userId);
        if ($this->vaults->findByUser($userId) === null) throw new HttpException(404, 'VAULT_NOT_INITIALIZED', 'Vault is not initialized');
        return [$userId, $auth->sessionId];
    }

    /** @return array{grace_id:string,grace_key:string,expires_at:string} */
    private function validOrForget(int $userId, string $sessionId, string $graceId): array
    {
        $wellFormed = preg_match('/^grace_[a-f0-9]{20}$/', $graceId) === 1;
        $grace = $wellFormed
            ? $this->repository->findValid($userId, $sessionId, $graceId, $this->idleSeconds(), $this->maxAgeSeconds())
            : null;
        if ($grace === null) {
            // One answer for unknown, foreign, idle, too old, or revoked: nothing leaks about why.
            // This session's grace that is no longer redeemable is forgotten.
            if ($wellFormed) $this->repository->deleteById($userId, $sessionId, $graceId);
            throw new HttpException(404, self::UNAVAILABLE, 'Unlock grace is not available');
        }
        return $grace;
    }

    private function enabled(): bool { return $this->idleSeconds() > 0 && $this->maxAgeSeconds() > 0; }
    private function idleSeconds(): int { return max(0, $this->config->getInt('VAULT_UNLOCK_GRACE_IDLE_SECONDS', 600)); }
    private function maxAgeSeconds(): int { return max(0, $this->config->getInt('VAULT_UNLOCK_GRACE_MAX_HOURS', 12)) * 3600; }

    /** @param array{grace_id:string,grace_key:string,expires_at:string} $grace */
    private function response(array $grace): array
    {
        return [
            'grace_id' => $grace['grace_id'],
            'grace_key' => rtrim(strtr(base64_encode($grace['grace_key']), '+/', '-_'), '='),
            'idle_timeout_seconds' => $this->idleSeconds(),
            'expires_at' => gmdate('Y-m-d\TH:i:s\Z', (int) strtotime($grace['expires_at'] . ' UTC')),
        ];
    }

    /** @param array{grace_id:string,expires_at:string} $grace */
    private function recordAudit(Request $request, AuthContext $auth, string $action, array $grace): void
    {
        try {
            $this->audit->record(
                $request,
                $auth->userId(),
                $auth->authType,
                $action,
                'vault_unlock_grace',
                $grace['grace_id'],
                ['resource_id' => $grace['grace_id'], 'expires_at' => $grace['expires_at'], 'result' => 'accepted']
            );
        } catch (Throwable) { /* an audit failure must not block unlocking */ }
    }
}
