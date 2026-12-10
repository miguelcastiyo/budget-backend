<?php

declare(strict_types=1);

use App\Auth\PasswordPolicy;
use App\Core\Config;
use App\Http\RequestOrigin;
use App\Http\HttpException;
use App\Http\Request;
use App\Http\Response;
use App\Http\Router;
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
$defaults = ['appearance' => ['theme' => 'system'], 'onboarding' => ['dismissed' => false]];
$assert(UserProfileRules::defaultPreferences() === $defaults, 'default preferences keep their shape');
$assert(UserProfileRules::normalizePreferences(null) === $defaults, 'missing preferences fall back to defaults');
$assert(UserProfileRules::normalizePreferences('not json') === $defaults, 'unparseable preferences fall back to defaults');
$assert(UserProfileRules::normalizePreferences('{"appearance":{"theme":"dark"},"onboarding":{"dismissed":true}}') === ['appearance' => ['theme' => 'dark'], 'onboarding' => ['dismissed' => true]], 'stored JSON preferences are decoded');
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
array_map('unlink', glob($rateLimitDir . '/*.json') ?: []);
@rmdir($rateLimitDir);

$previousRemoteAddr === null ? (function () { unset($_SERVER['REMOTE_ADDR']); })() : $_SERVER['REMOTE_ADDR'] = $previousRemoteAddr;
if ($previousHttps !== null) $_SERVER['HTTPS'] = $previousHttps;

echo "Backend core tests passed\n";
