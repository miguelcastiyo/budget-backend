<?php

declare(strict_types=1);

use App\Auth\PasswordPolicy;
use App\Core\App;
use App\Core\Config;
use App\Http\RequestOrigin;
use App\Http\HttpException;
use App\Http\Request;
use App\Http\Response;
use App\Http\Router;
use App\Http\SecurityHeaders;
use App\Monitoring\ProxyTrustMonitor;
use App\Monitoring\StructuredLogger;
use App\Security\RateLimiter;
use App\Support\ContextIconKeys;
use App\Support\Str;
use App\Support\UserProfileRules;

require __DIR__ . '/../src/bootstrap.php';

$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

$response = Response::json(['ok' => true], 201);
$assert($response->status === 201, 'json response keeps status');
$assert($response->body === '{"ok":true}', 'json response encodes compact JSON');
$assert(($response->headers['Content-Type'] ?? null) === 'application/json', 'json response sets content type');
$assert($response->withHeader('X-Test', 'yes')->headers['X-Test'] === 'yes', 'response headers are immutable');
$assert(Response::raw('csv', 202, ['Content-Type' => 'text/csv'])->status === 202, 'raw response keeps status');

$request = new Request('POST', '/api/v1/widgets/abc', '{"json_value":"from-json"}', ['page' => '1'], [], [], ['json_value' => 'from-post'], ['Content-Type' => 'application/json']);
$assert($request->header('content-type') === 'application/json', 'request headers are case-insensitive');
$assert($request->input('json_value') === 'from-post', 'request input prefers form fields');
$assert($request->json() === ['json_value' => 'from-json'], 'request decodes JSON');
$agent = new Request('GET', '/', '', [], [], [], [], ['User-Agent' => "Browser\xFF/1.0"]);
$assert(mb_check_encoding($agent->userAgentForStorage(), 'UTF-8'), 'stored user agent survives invalid UTF-8 bytes');

$router = new Router();
$router->add('GET', '/widgets/{widget_id}', static fn(Request $request, array $params): Response => Response::json(['widget_id' => $params['widget_id']]));
$routed = $router->dispatch(new Request('GET', '/widgets/abc-123', '', [], [], [], [], []));
$assert(json_decode($routed->body, true)['widget_id'] === 'abc-123', 'router passes named path parameters');
try {
    $router->dispatch(new Request('POST', '/widgets/abc-123', '', [], [], [], [], []));
    throw new RuntimeException('router accepted an unmatched method');
} catch (HttpException $error) {
    $assert($error->status === 404 && $error->errorCode === 'NOT_FOUND', 'router rejects unmatched methods');
}
$router->add('GET', '/request-only', static fn(Request $request): Response => Response::json(['ok' => true]));
$assert(json_decode($router->dispatch(new Request('GET', '/request-only', '', [], [], [], [], []))->body, true)['ok'] === true, 'router calls request-only handlers');
// A handler runs at most once: an error raised inside it is never retried.
$handlerRuns = 0;
$router->add('GET', '/fails-inside', static function (Request $request) use (&$handlerRuns): Response {
    $handlerRuns++;
    throw new ArgumentCountError('raised inside the handler');
});
try {
    $router->dispatch(new Request('GET', '/fails-inside', '', [], [], [], [], []));
    throw new RuntimeException('router swallowed a handler error');
} catch (ArgumentCountError) {
    $assert($handlerRuns === 1, 'router re-ran a handler after it failed');
}

$assert((bool) preg_match('/^tst_[a-f0-9]{20}$/', Str::randomId('tst')), 'random IDs retain the expected shape');
$assert(count(ContextIconKeys::all()) === 33, 'context icon vocabulary remains stable');
$assert(!ContextIconKeys::isValid('not-a-context-icon'), 'invalid context icon is rejected');

// Password policy: one rule for every place a password is set.
$passwordRejection = static function (string $password): ?string {
    try {
        PasswordPolicy::assertAcceptable($password);
        return null;
    } catch (HttpException $error) {
        if ($error->status !== 422 || $error->errorCode !== 'VALIDATION_ERROR') throw $error;
        $details = $error->details();
        return ($details[0]['field'] ?? null) === 'password' ? (string) ($details[0]['message'] ?? '') : 'wrong field';
    }
};
$assert($passwordRejection('') === 'must be at least 8 characters', 'empty password is rejected');
$assert($passwordRejection(str_repeat('a', 7)) === 'must be at least 8 characters', '7-byte password is rejected');
$assert($passwordRejection(str_repeat('a', 8)) === null, '8-byte password is accepted');
$assert($passwordRejection(str_repeat('é', 4)) === 'must be at least 8 characters', 'the minimum counts characters');
$assert($passwordRejection(str_repeat('é', 8)) === null, 'eight multibyte characters are accepted');
$assert($passwordRejection("password\0") === 'must be valid UTF-8 without null characters', 'null characters are rejected before bcrypt');
$assert($passwordRejection(str_repeat('a', 72)) === null, '72-byte password is accepted');
$assert($passwordRejection(str_repeat('a', 73)) === 'must be at most 72 bytes', '73-byte password is rejected instead of truncated');
$assert($passwordRejection(str_repeat('é', 36)) === null, '72-byte multibyte password is accepted');
$assert($passwordRejection(str_repeat('é', 37)) === 'must be at most 72 bytes', '74-byte multibyte password is rejected');
$hash = PasswordPolicy::hash('correct horse battery');
$assert(password_verify('correct horse battery', $hash) && !password_verify('correct horse battery!', $hash), 'policy hash verifies only the original password');
try {
    PasswordPolicy::hash(str_repeat('a', 73));
    throw new RuntimeException('hash accepted an over-length password');
} catch (HttpException $error) {
    $assert($error->status === 422, 'hash refuses over-length passwords');
}

// Profile rules shared by the auth and profile endpoints.
$defaults = ['appearance' => ['theme' => 'system', 'accent' => 'sage'], 'onboarding' => ['dismissed' => false]];
$assert(UserProfileRules::defaultPreferences() === $defaults, 'default preferences keep their shape');
$assert(UserProfileRules::normalizePreferences(null) === $defaults, 'missing preferences fall back to defaults');
$assert(UserProfileRules::normalizePreferences('not json') === $defaults, 'unparseable preferences fall back to defaults');
$assert(UserProfileRules::normalizePreferences('{"appearance":{"theme":"dark","accent":"ocean"},"onboarding":{"dismissed":true}}') === ['appearance' => ['theme' => 'dark', 'accent' => 'ocean'], 'onboarding' => ['dismissed' => true]], 'stored JSON preferences are decoded');
$assert(UserProfileRules::normalizePreferences('{"appearance":{"theme":"dark"},"onboarding":{"dismissed":true}}') === ['appearance' => ['theme' => 'dark', 'accent' => 'sage'], 'onboarding' => ['dismissed' => true]], 'stored preferences without accent use the default accent');
$assert(UserProfileRules::validatedPreferences(['appearance' => ['accent' => 'teal']])['appearance']['accent'] === 'teal', 'valid accent is kept');
foreach (['neon', 123] as $invalidAccent) {
    $assert(UserProfileRules::validatedPreferences(['appearance' => ['accent' => $invalidAccent]]) === $defaults, 'invalid accent falls back to sage');
}
$assert(UserProfileRules::validatedPreferences(['appearance' => ['theme' => 'neon'], 'onboarding' => ['dismissed' => 'yes'], 'extra' => 1]) === $defaults, 'invalid preference values and unknown keys are dropped');
$assert(UserProfileRules::normalizeAvatarUrl(' https://example.com/a.png ') === 'https://example.com/a.png', 'https avatar URL is accepted and trimmed');
$assert(UserProfileRules::normalizeAvatarUrl('javascript:alert(1)') === null, 'non-http avatar URL is rejected');
$assert(UserProfileRules::normalizeAvatarUrl('not a url') === null, 'malformed avatar URL is rejected');
$assert(UserProfileRules::normalizeAvatarUrl('https://example.com/' . str_repeat('a', 500)) === null, 'avatar URL over 512 characters is rejected');
$assert(UserProfileRules::normalizeAvatarUrl(null) === null, 'missing avatar URL stays null');
$assert(UserProfileRules::isOnboardingComplete('Miguel'), 'display name completes onboarding');
$assert(!UserProfileRules::isOnboardingComplete('   '), 'blank display name does not complete onboarding');

// Request origin: forwarded values are honored only from the verified trusted proxy.
$proxySecret = str_repeat('a1b2c3d4', 8);
$withEnv = static function (array $env, callable $fn): mixed {
    $previous = [];
    foreach ($env as $key => $value) {
        $previous[$key] = getenv($key);
        putenv($key . '=' . $value);
    }
    try {
        return $fn(Config::load(dirname(__DIR__)));
    } finally {
        foreach ($previous as $key => $value) {
            putenv($value === false ? $key : $key . '=' . $value);
        }
    }
};
$requestWith = static fn (array $headers): Request => new Request('POST', '/auth/sessions/password', '', [], [], [], [], $headers);
$fromProxy = static fn (string $secret, array $extra = []): Request => $requestWith([RequestOrigin::SECRET_HEADER => $secret] + $extra);
$previousRemoteAddr = $_SERVER['REMOTE_ADDR'] ?? null;
$previousHttps = $_SERVER['HTTPS'] ?? null;
$_SERVER['REMOTE_ADDR'] = '198.51.100.7';
unset($_SERVER['HTTPS']);

// Stale TRUST_PROXY_HEADERS / TRUSTED_PROXY_HOPS values (any hop count) must not re-enable X-Forwarded-For.
$staleConfig = ['TRUSTED_PROXY_SECRET' => $proxySecret, 'TRUST_PROXY_HEADERS' => 'true', 'TRUSTED_PROXY_HOPS' => '1'];
foreach (['0', '1', '2', '99', '-1', 'abc'] as $hops) {
    $withEnv(['TRUSTED_PROXY_HOPS' => $hops] + $staleConfig, static function (Config $config) use ($assert, $requestWith, $hops): void {
        $origin = new RequestOrigin($config);
        $spoofed = $requestWith(['X-Forwarded-For' => '203.0.113.1, 203.0.113.2, 203.0.113.3', 'X-Real-IP' => '203.0.113.4', 'X-Forwarded-Proto' => 'https']);
        $assert($origin->clientIp($spoofed) === '198.51.100.7', "direct request ignores X-Forwarded-For (hops={$hops})");
        $assert(!$origin->isHttps($spoofed), "direct request ignores X-Forwarded-Proto (hops={$hops})");
    });
}

$withEnv(['TRUSTED_PROXY_SECRET' => $proxySecret], static function (Config $config) use ($assert, $requestWith, $fromProxy, $proxySecret): void {
    $origin = new RequestOrigin($config);

    // Direct requests: forwarding headers without a valid secret are ignored.
    $assert($origin->clientIp($requestWith([])) === '198.51.100.7', 'direct request without headers uses REMOTE_ADDR');
    $assert($origin->clientIp($requestWith([RequestOrigin::CLIENT_IP_HEADER => '203.0.113.9'])) === '198.51.100.7', 'direct request cannot spoof client IP header without secret');
    $assert($origin->clientIp($fromProxy('wrong-secret', [RequestOrigin::CLIENT_IP_HEADER => '203.0.113.9'])) === '198.51.100.7', 'wrong proxy secret is not trusted');
    $assert($origin->clientIp($fromProxy(substr($proxySecret, 0, -1), [RequestOrigin::CLIENT_IP_HEADER => '203.0.113.9'])) === '198.51.100.7', 'truncated proxy secret is not trusted');
    $assert($origin->clientIp($fromProxy('', [RequestOrigin::CLIENT_IP_HEADER => '203.0.113.9'])) === '198.51.100.7', 'empty proxy secret is not trusted');
    $assert(!$origin->isHttps($requestWith([RequestOrigin::CLIENT_PROTO_HEADER => 'https'])), 'direct request cannot spoof client proto');

    // Trusted proxy requests.
    $assert($origin->isFromTrustedProxy($fromProxy($proxySecret)), 'matching secret identifies the trusted proxy');
    $assert($origin->clientIp($fromProxy($proxySecret, [RequestOrigin::CLIENT_IP_HEADER => '203.0.113.9'])) === '203.0.113.9', 'trusted proxy client IP is honored');
    $assert($origin->clientIp($fromProxy($proxySecret, [RequestOrigin::CLIENT_IP_HEADER => ' 2001:db8::1 '])) === '2001:db8::1', 'trusted proxy IPv6 client IP is honored');
    $assert($origin->clientIp($fromProxy($proxySecret, [RequestOrigin::CLIENT_IP_HEADER => '203.0.113.9', 'X-Forwarded-For' => '192.0.2.1'])) === '203.0.113.9', 'trusted proxy ignores X-Forwarded-For');
    $assert($origin->isHttps($fromProxy($proxySecret, [RequestOrigin::CLIENT_PROTO_HEADER => 'https'])), 'trusted proxy client proto is honored');
    $assert(!$origin->isHttps($fromProxy($proxySecret, [RequestOrigin::CLIENT_PROTO_HEADER => 'http'])), 'trusted proxy http proto is not https');

    // Trusted proxy with missing or malformed client IP falls back to REMOTE_ADDR.
    foreach (['', '   ', 'not-an-ip', '203.0.113.9, 192.0.2.1', '999.1.1.1', '203.0.113.9:443'] as $malformed) {
        $headers = $malformed === '' ? [] : [RequestOrigin::CLIENT_IP_HEADER => $malformed];
        $assert($origin->clientIp($fromProxy($proxySecret, $headers)) === '198.51.100.7', 'malformed or missing trusted client IP falls back: ' . json_encode($malformed));
    }

    $_SERVER['HTTPS'] = 'on';
    $assert($origin->isHttps($requestWith([])), 'TLS terminated by nginx counts as https');
    unset($_SERVER['HTTPS']);
});

// A secret that is unset or too short disables proxy trust entirely.
foreach (['', 'short-secret'] as $weakSecret) {
    $withEnv(['TRUSTED_PROXY_SECRET' => $weakSecret], static function (Config $config) use ($assert, $fromProxy, $weakSecret): void {
        $origin = new RequestOrigin($config);
        $assert($origin->clientIp($fromProxy($weakSecret, [RequestOrigin::CLIENT_IP_HEADER => '203.0.113.9'])) === '198.51.100.7', 'weak or unset proxy secret disables proxy trust');
    });
}

// Proxy secret status: the one judgement used for trust and for misconfiguration reports.
$withEnv(['TRUSTED_PROXY_SECRET' => $proxySecret], static function (Config $config) use ($assert, $requestWith, $fromProxy, $proxySecret): void {
    $origin = new RequestOrigin($config);
    $assert($origin->proxySecretStatus($requestWith([])) === RequestOrigin::PROXY_ABSENT, 'no secret header is absent');
    $assert($origin->proxySecretStatus($fromProxy('')) === RequestOrigin::PROXY_ABSENT, 'empty secret header is absent');
    $assert($origin->proxySecretStatus($fromProxy($proxySecret)) === RequestOrigin::PROXY_TRUSTED, 'matching secret is trusted');
    $assert($origin->proxySecretStatus($fromProxy('wrong-secret')) === RequestOrigin::PROXY_REJECTED_MISMATCH, 'wrong secret is a mismatch');
});
foreach (['', 'short-secret'] as $weakSecret) {
    $withEnv(['TRUSTED_PROXY_SECRET' => $weakSecret], static function (Config $config) use ($assert, $requestWith, $fromProxy, $proxySecret): void {
        $origin = new RequestOrigin($config);
        $assert($origin->proxySecretStatus($fromProxy($proxySecret)) === RequestOrigin::PROXY_REJECTED_BACKEND_UNSET, 'secret sent to a backend without a usable secret is reported as unset');
        $assert($origin->proxySecretStatus($requestWith([])) === RequestOrigin::PROXY_ABSENT, 'no header stays absent when the backend secret is unset');
    });
}

// Proxy trust monitor: a rejected proxy secret is logged (throttled), never silently ignored.
$monitorDir = sys_get_temp_dir() . '/budget-proxy-monitor-test-' . bin2hex(random_bytes(6));
$monitorLog = $monitorDir . '.log';
$previousErrorLog = ini_set('error_log', $monitorLog);
$monitorEntries = static function () use ($monitorLog): array {
    $entries = [];
    foreach ((is_file($monitorLog) ? file($monitorLog, FILE_IGNORE_NEW_LINES) : false) ?: [] as $line) {
        $json = strstr($line, '{');
        $entry = $json === false ? null : json_decode($json, true);
        if (is_array($entry) && ($entry['event'] ?? null) === ProxyTrustMonitor::EVENT) $entries[] = $entry;
    }
    return $entries;
};
$monitorFor = static fn (Config $config, string $stateDir): ProxyTrustMonitor => new ProxyTrustMonitor(new RequestOrigin($config), new StructuredLogger($config), $stateDir);
$proxied = static fn (string $secret, string $requestId): Request => new Request('GET', '/api/v1/me', '', [], [], [], [], [RequestOrigin::SECRET_HEADER => $secret, 'X-Request-ID' => $requestId]);

$withEnv(['TRUSTED_PROXY_SECRET' => $proxySecret], static function (Config $config) use ($assert, $monitorEntries, $monitorFor, $proxied, $requestWith, $proxySecret, $monitorDir, $monitorLog): void {
    $monitor = $monitorFor($config, $monitorDir);
    $monitor->check($requestWith([]));
    $monitor->check($proxied($proxySecret, 'trace-proxy-ok'));
    $assert($monitorEntries() === [], 'absent or valid proxy secret is not logged');

    $wrong = 'wrong-proxy-secret-value-0123456789';
    $monitor->check($proxied($wrong, 'trace-proxy-mismatch-1'));
    $monitor->check($proxied($wrong, 'trace-proxy-mismatch-2'));
    $entries = $monitorEntries();
    $assert(count($entries) === 1, 'repeated mismatches within the interval are logged once, got ' . count($entries));
    $entry = $entries[0];
    $assert($entry['level'] === 'warning' && $entry['context']['result'] === RequestOrigin::PROXY_REJECTED_MISMATCH, 'mismatch is logged as a warning with its reason');
    $assert($entry['context']['request_id'] === 'trace-proxy-mismatch-1' && $entry['context']['path'] === '/api/v1/me' && $entry['context']['method'] === 'GET', 'mismatch log carries request ID, method and path');
    $assert($entry['message'] !== '[operational message omitted]' && str_contains($entry['message'], 'REMOTE_ADDR'), 'mismatch log message survives the operational filter: ' . $entry['message']);
    $raw = (string) file_get_contents($monitorLog);
    $assert(!str_contains($raw, $wrong) && !str_contains($raw, $proxySecret), 'neither the presented nor the expected secret is logged');

    // An expired stamp allows the next report.
    file_put_contents($monitorDir . '/proxy-secret-rejected-' . RequestOrigin::PROXY_REJECTED_MISMATCH . '.stamp', (string) (time() - ProxyTrustMonitor::LOG_INTERVAL_SECONDS - 1));
    $monitor->check($proxied($wrong, 'trace-proxy-mismatch-3'));
    $assert(count($monitorEntries()) === 2, 'mismatch is logged again once the interval has passed');

    // State that can't be stored must not hide the warning.
    $blocked = $monitorFor($config, $monitorLog . '/not-a-directory');
    $blocked->check($proxied($wrong, 'trace-proxy-mismatch-4'));
    $assert(count($monitorEntries()) === 3, 'unwritable throttle state still logs the mismatch');
});

$withEnv(['TRUSTED_PROXY_SECRET' => ''], static function (Config $config) use ($assert, $monitorEntries, $monitorFor, $proxied, $proxySecret, $monitorDir): void {
    $monitorFor($config, $monitorDir)->check($proxied($proxySecret, 'trace-proxy-unset'));
    $entries = $monitorEntries();
    $last = end($entries);
    $assert(count($entries) === 4 && $last['context']['result'] === RequestOrigin::PROXY_REJECTED_BACKEND_UNSET, 'unset backend secret is reported separately from the mismatch throttle');
});

// Wired into App::serve for every request, including probes that never build the app.
$withEnv(['TRUSTED_PROXY_SECRET' => $proxySecret, 'RATE_LIMIT_STORAGE_PATH' => $monitorDir . '/served'], static function () use ($assert, $monitorEntries): void {
    $serveProbe = static fn (array $headers): Response => App::serve(new Request('GET', '/api/v1/health', '', [], [], [], [], $headers));
    $assert($serveProbe(['X-Request-ID' => 'trace-proxy-served-none'])->status === 200, 'probe without proxy header still answers');
    $assert(count($monitorEntries()) === 4, 'probe without proxy header is not logged');
    $assert($serveProbe([RequestOrigin::SECRET_HEADER => 'wrong-proxy-secret-value-0123456789', 'X-Request-ID' => 'trace-proxy-served'])->status === 200, 'probe with a rejected proxy secret still answers');
    $entries = $monitorEntries();
    $last = end($entries);
    $assert(count($entries) === 5 && $last['context']['request_id'] === 'trace-proxy-served', 'App::serve reports a rejected proxy secret');
});

ini_set('error_log', $previousErrorLog === false ? '' : $previousErrorLog);
foreach ([$monitorDir . '/served', $monitorDir] as $dir) {
    array_map('unlink', glob($dir . '/*') ?: []);
    @rmdir($dir);
}
@unlink($monitorLog);

// Regression: rotating spoofed forwarding headers on direct requests must not reset the auth rate limit.
$rateLimitDir = sys_get_temp_dir() . '/budget-rate-limit-test-' . bin2hex(random_bytes(6));
$withEnv(['TRUSTED_PROXY_SECRET' => $proxySecret, 'RATE_LIMIT_STORAGE_PATH' => $rateLimitDir], static function (Config $config) use ($assert, $requestWith, $fromProxy, $proxySecret): void {
    $origin = new RequestOrigin($config);
    $limiter = new RateLimiter($config);
    $max = 3;
    $attempt = static function (Request $request) use ($origin, $limiter, $max): bool {
        try {
            $limiter->hit('auth:/auth/sessions/password:' . $origin->clientIp($request), $max, 60);
            return true;
        } catch (HttpException $error) {
            if ($error->status !== 429) throw $error;
            return false;
        }
    };

    $allowed = 0;
    for ($i = 1; $i <= $max + 2; $i++) {
        $spoofed = $requestWith([
            'X-Forwarded-For' => "192.0.2.{$i}",
            RequestOrigin::CLIENT_IP_HEADER => "192.0.2.{$i}",
            RequestOrigin::SECRET_HEADER => "guess-{$i}",
        ]);
        $allowed += $attempt($spoofed) ? 1 : 0;
    }
    $assert($allowed === $max, 'spoofed forwarding headers cannot bypass the auth rate limit on direct requests');

    // Distinct real clients behind the trusted proxy keep separate buckets.
    $assert($attempt($fromProxy($proxySecret, [RequestOrigin::CLIENT_IP_HEADER => '203.0.113.50'])), 'trusted proxy client has its own bucket');
    $assert($attempt($fromProxy($proxySecret, [RequestOrigin::CLIENT_IP_HEADER => '203.0.113.51'])), 'proxied clients are not limited by the proxy egress IP');
});
// A rate-limited client is told how long to wait: Retry-After header, details, and message.
$withEnv(['RATE_LIMIT_STORAGE_PATH' => $rateLimitDir], static function (Config $config) use ($assert): void {
    $limiter = new RateLimiter($config);
    $key = 'retry-after-test:' . bin2hex(random_bytes(4));
    $limiter->hit($key, 2, 120);
    $limiter->hit($key, 2, 120);
    try {
        $limiter->hit($key, 2, 120);
        throw new RuntimeException('third attempt was not rate limited');
    } catch (HttpException $error) {
        $assert($error->status === 429 && $error->errorCode === 'RATE_LIMITED', 'rate limit returns 429 RATE_LIMITED');
        $retryAfter = (int) ($error->headers['Retry-After'] ?? 0);
        $assert($retryAfter >= 118 && $retryAfter <= 120, 'Retry-After reflects the remaining window');
        $assert($error->details() === [['field' => 'retry_after_seconds', 'message' => (string) $retryAfter]], 'rate limit details carry retry_after_seconds');
        $assert($error->getMessage() === 'Too many attempts. Try again in 2 minutes.', 'rate limit message names the wait: ' . $error->getMessage());
    }
});
$assert(RateLimiter::describeWait(1) === '1 second', 'wait of one second');
$assert(RateLimiter::describeWait(45) === '45 seconds', 'wait under a minute is in seconds');
$assert(RateLimiter::describeWait(60) === '1 minute', 'wait of one minute');
$assert(RateLimiter::describeWait(61) === '2 minutes', 'wait rounds up to whole minutes');
$assert(RateLimiter::describeWait(600) === '10 minutes', 'wait of ten minutes');
array_map('unlink', glob($rateLimitDir . '/*.json') ?: []);
@rmdir($rateLimitDir);

// Request IDs: one rule for logs, error reports and the X-Request-ID header.
$withRequestId = static fn (?string $id): Request => new Request('GET', '/me', '', [], [], [], [], $id === null ? [] : ['X-Request-ID' => $id]);
$assert($withRequestId('trace-1234.abc:XYZ_9')->id() === 'trace-1234.abc:XYZ_9', 'valid incoming request ID is echoed');
foreach ([null, '', 'short', str_repeat('a', 129), 'has space here', "inject\r\nX: y"] as $invalidId) {
    $assert(preg_match('/^req_[a-f0-9]{24}$/', $withRequestId($invalidId)->id()) === 1, 'invalid incoming request ID is replaced: ' . json_encode($invalidId));
}
$stableRequest = $withRequestId(null);
$assert($stableRequest->id() === $stableRequest->id(), 'request ID is stable for a request');

// Security headers: the single definition used by API responses and health probes.
$expectedSecurityHeaders = [
    'X-Content-Type-Options' => 'nosniff',
    'X-Frame-Options' => 'DENY',
    'Referrer-Policy' => 'no-referrer',
    'Permissions-Policy' => 'camera=(), microphone=(), geolocation=()',
    'Cross-Origin-Resource-Policy' => 'same-origin',
    'Content-Security-Policy' => "default-src 'none'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'",
];
$hstsValue = 'max-age=31536000; includeSubDomains';
$withEnv(['TRUSTED_PROXY_SECRET' => ''], static function (Config $config) use ($assert, $withRequestId, $expectedSecurityHeaders, $hstsValue): void {
    $headers = new SecurityHeaders(new RequestOrigin($config));
    $request = $withRequestId('trace-headers-1');
    unset($_SERVER['HTTPS']);
    $plain = $headers->apply($request, Response::json(['ok' => true]))->headers;
    $assert($plain === ['Content-Type' => 'application/json'] + $expectedSecurityHeaders + ['X-Request-ID' => 'trace-headers-1'], 'security headers match the expected set over HTTP');
    $_SERVER['HTTPS'] = 'on';
    $secure = $headers->apply($request, Response::json(['ok' => true]))->headers;
    unset($_SERVER['HTTPS']);
    $assert(($secure['Strict-Transport-Security'] ?? null) === $hstsValue, 'HSTS is added over HTTPS');
});

// Health probes: answered before the app is built; /health never opens a database connection.
$probe = static fn (string $method, string $path): ?Response => App::probe(new Request($method, $path, '', [], [], [], [], ['X-Request-ID' => 'trace-probe-1']));
$previousErrorLog = ini_set('error_log', '/dev/null');
$withEnv(['DB_DSN' => 'mysql:host=127.0.0.1;port=1;dbname=unreachable', 'DB_CONNECT_TIMEOUT_SECONDS' => '1', 'TRUSTED_PROXY_SECRET' => ''], static function () use ($assert, $probe, $expectedSecurityHeaders): void {
    foreach ([['GET', '/health'], ['GET', '/ready'], ['POST', '/api/v1/health'], ['GET', '/api/v1/me'], ['GET', '/api/v1/healthz'], ['HEAD', '/api/v1/ready']] as [$method, $path]) {
        $assert($probe($method, $path) === null, "probe ignores {$method} {$path}");
    }
    foreach (['/api/v1/health'] as $path) {
        $live = $probe('GET', $path);
        $body = json_decode((string) $live?->body, true);
        $assert($live !== null && $live->status === 200 && ($body['ok'] ?? null) === true && ($body['check'] ?? null) === 'health', "{$path} is alive even with the database unreachable");
        $assert(array_intersect_assoc($expectedSecurityHeaders, $live->headers) === $expectedSecurityHeaders && ($live->headers['X-Request-ID'] ?? null) === 'trace-probe-1', "{$path} carries the shared security headers");
    }
    foreach (['/api/v1/ready'] as $path) {
        $ready = $probe('GET', $path);
        $body = json_decode((string) $ready?->body, true);
        $assert($ready !== null && $ready->status === 503 && ($body['ok'] ?? null) === false && ($body['dependencies']['database'] ?? null) === 'error', "{$path} reports an unreachable database as 503");
        $assert(array_intersect_assoc($expectedSecurityHeaders, $ready->headers) === $expectedSecurityHeaders, "{$path} failure carries the shared security headers");
    }
});
ini_set('error_log', $previousErrorLog === false ? '' : $previousErrorLog);

// Startup failure: if the app can't be built (database down), answer with the JSON 500 envelope,
// shared headers and one log line, and never call the alert webhook.
$webhookListener = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
$assert($webhookListener !== false, 'could not open webhook listener');
$webhookUrl = 'http://' . stream_socket_get_name($webhookListener, false) . '/alert';
$startupLog = sys_get_temp_dir() . '/budget-startup-log-' . bin2hex(random_bytes(6));
$previousErrorLog = ini_set('error_log', $startupLog);
$serve = static fn (string $path, string $requestId): Response => App::serve(new Request('GET', $path, '', [], [], [], [], ['X-Request-ID' => $requestId]));
$unreachableDb = ['DB_DSN' => 'mysql:host=127.0.0.1;port=1;dbname=unreachable', 'DB_CONNECT_TIMEOUT_SECONDS' => '1', 'TRUSTED_PROXY_SECRET' => '', 'ERROR_ALERT_WEBHOOK_URL' => $webhookUrl];
$expectedErrorBody = ['error' => ['code' => 'INTERNAL_ERROR', 'message' => 'Internal server error', 'details' => []]];

$withEnv($unreachableDb + ['APP_ENV' => 'production', 'APP_DEBUG' => 'true'], static function () use ($assert, $serve, $expectedErrorBody, $expectedSecurityHeaders): void {
    $failed = $serve('/api/v1/me', 'trace-startup-prod');
    $assert($failed->status === 500, 'startup failure returns 500, got ' . $failed->status);
    $assert(json_decode($failed->body, true) === $expectedErrorBody, 'production startup failure returns the plain error envelope: ' . $failed->body);
    $assert(($failed->headers['Content-Type'] ?? null) === 'application/json', 'startup failure is JSON');
    $assert(array_intersect_assoc($expectedSecurityHeaders, $failed->headers) === $expectedSecurityHeaders, 'startup failure carries the shared security headers');
    $assert(($failed->headers['X-Request-ID'] ?? null) === 'trace-startup-prod', 'startup failure echoes the request ID');
    $assert($serve('/api/v1/health', 'trace-startup-live')->status === 200, 'liveness still answers while the app cannot start');
});
$withEnv($unreachableDb + ['APP_ENV' => 'local', 'APP_DEBUG' => 'true'], static function () use ($assert, $serve): void {
    $body = json_decode($serve('/api/v1/me', 'trace-startup-debug')->body, true);
    $assert(($body['error']['debug']['type'] ?? null) === 'PDOException', 'local debug mode names the exception type');
});

ini_set('error_log', $previousErrorLog === false ? '' : $previousErrorLog);
$logLines = array_values(array_filter(file($startupLog, FILE_IGNORE_NEW_LINES) ?: [], static fn (string $line): bool => str_contains($line, 'trace-startup-prod')));
@unlink($startupLog);
$assert(count($logLines) === 1 && str_contains($logLines[0], 'server_error') && str_contains($logLines[0], '/api/v1/me') && str_contains($logLines[0], '500'), 'startup failure is logged once with request ID, route and status: ' . json_encode($logLines));
$assert(@stream_socket_accept($webhookListener, 0) === false, 'startup failure must not call the alert webhook');
fclose($webhookListener);

$previousRemoteAddr === null ? (function () { unset($_SERVER['REMOTE_ADDR']); })() : $_SERVER['REMOTE_ADDR'] = $previousRemoteAddr;
if ($previousHttps !== null) $_SERVER['HTTPS'] = $previousHttps;

echo "Backend core tests passed\n";
