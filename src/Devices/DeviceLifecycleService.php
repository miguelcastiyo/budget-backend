<?php

declare(strict_types=1);

namespace App\Devices;

use App\Auth\AuthContext;
use App\Auth\SessionTransaction;
use App\Privacy\RecentAuthGuard;
use App\Http\HttpException;
use App\Privacy\QuickUnlockRepository;
use App\Privacy\UnlockGraceRepository;
use App\Security\AuditLogger;
use App\Http\Request;
use PDO;

final class DeviceLifecycleService
{
    public function __construct(private readonly PDO $pdo, private readonly QuickUnlockRepository $quickUnlock, private readonly AuditLogger $audit, private readonly ?UnlockGraceRepository $unlockGrace = null) {}

    public function remove(AuthContext $auth, Request $httpRequest, string $deviceId, RecentAuthGuard $guard): array
    {
        if ($auth->authType !== 'session' || $auth->sessionId === null) throw new HttpException(403, 'SESSION_REQUIRED', 'Interactive session required');
        $userId = $auth->userId();
        $params = [':user_id' => $userId, ':device_id' => $deviceId];
        $transaction = new SessionTransaction($this->pdo);
        $transaction->withRecentAuth($auth, $guard, function () use ($userId, $deviceId, $params): void {
            $select = $this->pdo->prepare('SELECT 1 FROM user_sessions WHERE user_id = :user_id AND device_id = :device_id LIMIT 1 FOR UPDATE');
            $select->execute($params);
            if ($select->fetchColumn() === false && !$this->quickUnlock->hasDevice($userId, $deviceId)) {
                throw new HttpException(404, 'DEVICE_NOT_FOUND', 'Device was not found');
            }
            $this->quickUnlock->revokeByDevice($userId, $deviceId);
            $this->unlockGrace?->deleteForDevice($userId, $deviceId);
            $sessions = $this->pdo->prepare('UPDATE user_sessions SET revoked_at = UTC_TIMESTAMP() WHERE user_id = :user_id AND device_id = :device_id AND revoked_at IS NULL');
            $sessions->execute($params);
        });

        $current = $auth->deviceId !== null && hash_equals($auth->deviceId, $deviceId);
        try {
            $this->audit->record($httpRequest, $userId, $auth->authType, 'device.removed', 'device', $deviceId, ['current_device' => $current]);
        } catch (\Throwable) {
            // Audit failure must not undo committed authorization revocation.
        }
        return ['status' => 'removed', 'device_id' => $deviceId, 'current_device' => $current];
    }
}
