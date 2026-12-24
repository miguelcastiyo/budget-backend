<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Auth\AuthService;
use App\Http\HttpException;
use App\Http\Request;
use App\Http\Response;
use App\Privacy\RecentAuthGuard;
use App\Devices\DeviceLifecycleService;
use PDO;

final class DeviceController
{
    public function __construct(private readonly PDO $pdo, private readonly AuthService $auth, private readonly RecentAuthGuard $recentAuth, private readonly DeviceLifecycleService $lifecycle)
    {
    }

    public function list(Request $request): Response
    {
        $ctx = $this->auth->requireAuth($request);
        $stmt = $this->pdo->prepare(
            "SELECT device_id, client_type, user_agent, created_at, last_seen_at, expires_at, revoked_at,
                    CASE
                        WHEN revoked_at IS NOT NULL THEN 'revoked'
                        WHEN expires_at > CURRENT_TIMESTAMP THEN 'active'
                        ELSE 'expired'
                    END AS status
             FROM user_sessions WHERE user_id = :user_id
             ORDER BY COALESCE(last_seen_at, created_at) DESC, id DESC"
        );
        $stmt->execute([':user_id' => $ctx->userId()]);

        $groups = [];
        foreach ($stmt as $row) {
            $id = (string) $row['device_id'];
            // Prefer the most recent live session when a device has one.
            if (!isset($groups[$id]) || ($groups[$id]['status'] !== 'active' && $row['status'] === 'active')) {
                $groups[$id] = $row;
            }
        }

        $quick = $this->pdo->prepare(
            "SELECT device_id, MIN(created_at) AS created_at, MAX(last_used_at) AS last_seen_at,
                    MAX(status = 'active') AS has_active
             FROM vault_quick_unlock_credentials
             WHERE user_id = :user_id AND status IN ('active', 'pending')
             GROUP BY device_id
             ORDER BY COALESCE(MAX(last_used_at), MIN(created_at)) DESC, device_id"
        );
        $quick->execute([':user_id' => $ctx->userId()]);
        $quickStatuses = [];
        foreach ($quick as $row) {
            $id = (string) $row['device_id'];
            $quickStatuses[$id] = (int) $row['has_active'] === 1 ? 'enabled' : 'pending';
            $groups[$id] ??= [
                'device_id' => $id,
                'client_type' => null,
                'user_agent' => null,
                'created_at' => $row['created_at'],
                'last_seen_at' => $row['last_seen_at'],
                'expires_at' => null,
                'revoked_at' => null,
                'status' => 'expired',
            ];
        }
        $currentDevice = $ctx->deviceId ?: $ctx->sessionId;

        $items = array_map(static function (array $row) use ($quickStatuses, $currentDevice): array {
            $id = (string) $row['device_id'];
            $clientType = $row['client_type'];
            return [
                'id' => $id,
                'device_id' => $id,
                'client_type' => $clientType,
                'label' => $clientType === null ? 'Device' : self::label((string) ($row['user_agent'] ?? ''), $clientType),
                'created_at' => (string) $row['created_at'],
                'last_seen_at' => $row['last_seen_at'],
                'expires_at' => $row['expires_at'],
                'revoked_at' => $row['revoked_at'],
                'is_current' => $currentDevice === $id,
                'status' => (string) $row['status'],
                'quick_unlock' => ['status' => $quickStatuses[$id] ?? 'not_enabled'],
            ];
        }, array_values($groups));
        return Response::json(['items' => $items]);
    }

    public function revoke(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireAuth($request);
        $this->recentAuth->requireRecentInteractiveSession($ctx);
        $id = (string) ($params['device_id'] ?? $params['session_id'] ?? '');
        if ($id === '') throw new HttpException(422, 'VALIDATION_ERROR', 'Session id is required');
        return Response::json($this->lifecycle->remove($ctx, $request, $id, $this->recentAuth));
    }

    private static function label(string $userAgent, string $clientType): string
    {
        if ($clientType === 'native') return 'Native app';
        if (stripos($userAgent, 'Safari') !== false && stripos($userAgent, 'Chrome') === false) return stripos($userAgent, 'iPhone') !== false ? 'Safari on iPhone' : 'Safari';
        if (stripos($userAgent, 'Chrome') !== false) return 'Chrome on desktop';
        return 'Web browser';
    }
}
