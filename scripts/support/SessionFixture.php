<?php

declare(strict_types=1);

use App\Auth\AuthService;
use App\Auth\SessionIssuer;
use App\Core\Config;
use App\Http\Request;

/** Create a genuine session for tests that call services directly. */
function issueSessionFixture(PDO $pdo, Config $config, int $userId, ?string $deviceId = null): array
{
    $request = new Request('GET', '/', '', [], [], [], [], $deviceId === null ? [] : ['X-Budget-Device-ID' => $deviceId]);
    $issued = (new SessionIssuer($pdo, $config))->create($userId, 'native', $request);
    $headers = [
        'Authorization' => 'Session ' . $issued['token'],
        'X-Recent-Auth-Token' => $issued['recent_auth']['token'],
    ];
    $auth = (new AuthService($pdo, $config))->requireAuth(new Request('GET', '/', '', [], [], [], [], $headers));
    return [$auth, $headers];
}
