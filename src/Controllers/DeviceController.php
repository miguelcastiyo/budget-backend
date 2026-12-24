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

        $quick = $this->pdo->prepare("SELECT DISTINCT device_id FROM vault_quick_unlock_credentials WHERE user_id = :user_id AND status = 'active'");
        $quick->execute([':user_id' => $ctx->userId()]);
        $quickIds = array_fill_keys($quick->fetchAll(PDO::FETCH_COLUMN), true);
        $currentDevice = $ctx->deviceId ?: $ctx->sessionId;

        $items = array_map(static function (array $row) use ($quickIds, $currentDevice): array {
            $id = (string) $row['device_id'];
            $clientType = (string) $row['client_type'];
            return [
                'id' => $id,
                'device_id' => $id,
                'client_type' => $clientType,
                'label' => self::label((string) ($row['user_agent'] ?? ''), $clientType),
                'created_at' => (string) $row['created_at'],
                'last_seen_at' => $row['last_seen_at'],
                'expires_at' => (string) $row['expires_at'],
                'revoked_at' => $row['revoked_at'],
                'is_current' => $currentDevice === $id,
                'status' => (string) $row['status'],
                'quick_unlock' => ['status' => isset($quickIds[$id]) ? 'enabled' : 'not_enabled'],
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
