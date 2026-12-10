<?php

declare(strict_types=1);

namespace App\Security;

use App\Http\RequestOrigin;
use App\Http\Request;
use App\Monitoring\OperationalMetadata;
use App\Support\Str;
use PDO;

final class AuditLogger
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly ?RequestOrigin $requestOrigin = null
    )
    {
    }

    /** @param array<string,mixed> $metadata */
    public function record(
        Request $request,
        ?int $actorUserId,
        string $actorAuthType,
        string $action,
        string $targetType,
        ?string $targetId = null,
        array $metadata = []
    ): void {
        $metadataJson = json_encode($this->redactMetadata($metadata), JSON_UNESCAPED_SLASHES);
        if ($metadataJson === false) {
            $metadataJson = '{}';
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO audit_logs (
                event_id,
                actor_user_id,
                actor_auth_type,
                action,
                target_type,
                target_id,
                ip_address,
                user_agent,
                metadata
            ) VALUES (
                :event_id,
                :actor_user_id,
                :actor_auth_type,
                :action,
                :target_type,
                :target_id,
                :ip_address,
                :user_agent,
                :metadata
            )'
        );

        $stmt->execute([
            ':event_id' => Str::randomId('aud'),
            ':actor_user_id' => $actorUserId,
            ':actor_auth_type' => $actorAuthType,
            ':action' => $action,
            ':target_type' => $targetType,
            ':target_id' => $targetId,
            ':ip_address' => $this->ipAddress($request),
            ':user_agent' => substr((string) ($request->header('User-Agent') ?? ''), 0, 255),
            ':metadata' => $metadataJson,
        ]);
    }

    /** @param array<string,mixed> $metadata
     *  @return array<string,mixed>
     */
    private function redactMetadata(array $metadata): array
    {
        return OperationalMetadata::allowList($metadata);
    }

    private function ipAddress(Request $request): ?string
    {
        $ip = $this->requestOrigin !== null
            ? $this->requestOrigin->clientIp($request)
            : trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
        return ($ip === '' || $ip === 'unknown') ? null : substr($ip, 0, 45);
    }
}
