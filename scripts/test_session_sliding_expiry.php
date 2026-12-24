<?php

declare(strict_types=1);

// Sliding session expiry: an active session is extended to SESSION_TTL_HOURS
// from now (bounded by SESSION_MAX_AGE_DAYS after creation, never shortened),
// and a cookie session is handed back for the response to re-send its cookie.

if (getenv('PRIVACY_PARITY_TEST') !== '1') {
    fwrite(STDOUT, "Skipping session sliding-expiry test: set PRIVACY_PARITY_TEST=1\n");
    exit(0);
}

$dsn = (string) getenv('DB_DSN');
if (!preg_match('/^mysql:.*dbname=([^;]+)/', $dsn, $match) || !str_ends_with($match[1], '_privacy_parity_test')) {
    fwrite(STDERR, "DB_DSN must point to the dedicated *_privacy_parity_test database\n");
    exit(2);
}

require __DIR__ . '/../src/bootstrap.php';

use App\Auth\AuthService;
use App\Auth\SessionIssuer;
use App\Core\Config;
use App\Http\HttpException;
use App\Http\Request;
use App\Support\Str;

$pdo = new PDO($dsn, (string) getenv('DB_USER'), (string) getenv('DB_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec("SET time_zone = '+00:00'");
$suffix = bin2hex(random_bytes(6));
$userId = null;
const TTL_HOURS = 168;
const MAX_AGE_DAYS = 90;

function check(bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); }

function authService(PDO $pdo, int $maxAgeDays = MAX_AGE_DAYS): AuthService
{
    putenv('SESSION_TTL_HOURS=' . TTL_HOURS);
    putenv('SESSION_MAX_AGE_DAYS=' . $maxAgeDays);
    putenv('SESSION_LAST_SEEN_UPDATE_INTERVAL_SECONDS=300');
    return new AuthService($pdo, Config::load(dirname(__DIR__)));
}

/**
 * Inserts a session with times relative to now (in seconds) and returns its token.
 * $lastSeenAgo and $createdAgo are seconds in the past; $expiresIn is seconds in the future (negative = expired).
 */
function insertSession(PDO $pdo, int $userId, string $label, int $createdAgo, int $expiresIn, int $lastSeenAgo, bool $revoked = false): string
{
    $sessionId = 'ses_slide_' . $label . '_' . bin2hex(random_bytes(4));
    $secret = Str::randomHex(20);
    $stmt = $pdo->prepare(
        'INSERT INTO user_sessions (session_id, user_id, device_id, session_secret_hash, csrf_token_hash, client_type, user_agent, last_seen_at, created_at, expires_at, revoked_at)
         VALUES (:session_id, :user_id, :device_id, :secret_hash, :csrf_hash, \'web\', \'sliding-expiry-test\',
                 DATE_SUB(UTC_TIMESTAMP(), INTERVAL :last_seen_ago SECOND), DATE_SUB(UTC_TIMESTAMP(), INTERVAL :created_ago SECOND),
                 DATE_ADD(UTC_TIMESTAMP(), INTERVAL :expires_in SECOND), ' . ($revoked ? 'UTC_TIMESTAMP()' : 'NULL') . ')'
    );
    $stmt->execute([
        ':session_id' => $sessionId, ':user_id' => $userId, ':device_id' => 'dev_slide_' . bin2hex(random_bytes(6)),
        ':secret_hash' => Str::hashSha256($secret), ':csrf_hash' => Str::hashSha256('csrf-' . $sessionId),
        ':last_seen_ago' => $lastSeenAgo, ':created_ago' => $createdAgo, ':expires_in' => $expiresIn,
    ]);
    return $sessionId . '.' . $secret;
}

function expiresInSeconds(PDO $pdo, string $token): int
{
    $stmt = $pdo->prepare('SELECT TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), expires_at) FROM user_sessions WHERE session_id = :session_id');
    $stmt->execute([':session_id' => explode('.', $token, 2)[0]]);
    return (int) $stmt->fetchColumn();
}

function cookieGet(string $token): Request { return new Request('GET', '/api/v1/me', '', [], ['sid' => $token], [], [], ['User-Agent' => 'sliding-expiry-test']); }
function headerGet(string $token): Request { return new Request('GET', '/api/v1/me', '', [], [], [], [], ['Authorization' => 'Session ' . $token, 'User-Agent' => 'sliding-expiry-test']); }
function near(int $actual, int $expected, string $message): void { check(abs($actual - $expected) <= 5, $message . " (expected ~{$expected}s, got {$actual}s)"); }

$week = TTL_HOURS * 3600;
$day = 86400;

try {
    $pdo->prepare("INSERT INTO users (email, display_name, email_verified, role, is_active, financial_privacy_state) VALUES (:email, 'Sliding Expiry Test', 1, 'member', 1, 'encrypted')")
        ->execute([':email' => "sliding-{$suffix}@example.test"]);
    $userId = (int) $pdo->lastInsertId();

    // 1. Active cookie session close to expiry is extended to a full TTL, and the cookie is renewed once.
    $auth = authService($pdo);
    $token = insertSession($pdo, $userId, 'active', 6 * $day, 3600, 600);
    $auth->requireAuth(cookieGet($token));
    near(expiresInSeconds($pdo, $token), $week, 'active session was not extended to a full TTL');
    $renewal = $auth->takeCookieRenewal();
    check(is_array($renewal) && $renewal['token'] === $token, 'cookie session renewal was not reported');
    near($renewal['max_age'], $week, 'renewed cookie Max-Age does not match the new expiry');
    check($auth->takeCookieRenewal() === null, 'cookie renewal was reported twice');

    putenv('SESSION_MAX_AGE_DAYS=1');
    $issued = (new SessionIssuer($pdo, Config::load(dirname(__DIR__))))->create($userId, 'native', headerGet($token));
    near(expiresInSeconds($pdo, $issued['token']), $day, 'initial lifetime exceeded the absolute session cap');

    // 2. Within the last-seen interval nothing is written and no cookie is renewed.
    $auth = authService($pdo);
    $recent = insertSession($pdo, $userId, 'recent', $day, 3600, 60);
    $auth->requireAuth(cookieGet($recent));
    near(expiresInSeconds($pdo, $recent), 3600, 'session was extended inside the last-seen interval');
    check($auth->takeCookieRenewal() === null, 'cookie renewed inside the last-seen interval');

    // 3. Extension stops at the absolute maximum age.
    $auth = authService($pdo);
    $nearCap = insertSession($pdo, $userId, 'nearcap', (MAX_AGE_DAYS - 2) * $day, 3600, 600);
    $auth->requireAuth(cookieGet($nearCap));
    near(expiresInSeconds($pdo, $nearCap), 2 * $day, 'session was extended past SESSION_MAX_AGE_DAYS');
    near($auth->takeCookieRenewal()['max_age'] ?? -1, 2 * $day, 'capped cookie Max-Age incorrect');

    // 4. A session already past the cap is never shortened, and its cookie is not touched.
    $auth = authService($pdo);
    $pastCap = insertSession($pdo, $userId, 'pastcap', (MAX_AGE_DAYS + 5) * $day, 3600, 600);
    $auth->requireAuth(cookieGet($pastCap));
    near(expiresInSeconds($pdo, $pastCap), 3600, 'session past the cap was shortened or extended');
    check($auth->takeCookieRenewal() === null, 'cookie renewed for a session past the cap');

    // 5. Header (native) sessions are extended in the database without a cookie.
    $auth = authService($pdo);
    $native = insertSession($pdo, $userId, 'native', $day, 3600, 600);
    $auth->requireAuth(headerGet($native));
    near(expiresInSeconds($pdo, $native), $week, 'header session was not extended');
    check($auth->takeCookieRenewal() === null, 'cookie renewal reported for a header session');

    // 6. SESSION_MAX_AGE_DAYS=0 restores fixed expiry but still records activity.
    $auth = authService($pdo, 0);
    $fixed = insertSession($pdo, $userId, 'fixed', $day, 3600, 600);
    $auth->requireAuth(cookieGet($fixed));
    near(expiresInSeconds($pdo, $fixed), 3600, 'session extended with sliding expiry disabled');
    check($auth->takeCookieRenewal() === null, 'cookie renewed with sliding expiry disabled');
    $seen = $pdo->prepare('SELECT TIMESTAMPDIFF(SECOND, last_seen_at, UTC_TIMESTAMP()) FROM user_sessions WHERE session_id = :session_id');
    $seen->execute([':session_id' => explode('.', $fixed, 2)[0]]);
    check((int) $seen->fetchColumn() <= 5, 'last_seen_at was not updated with sliding expiry disabled');

    // 7. Expired and revoked sessions are still rejected and never revived.
    $auth = authService($pdo);
    foreach (['expired' => insertSession($pdo, $userId, 'expired', 8 * $day, -60, 600), 'revoked' => insertSession($pdo, $userId, 'revoked', $day, 3600, 600, true)] as $label => $deadToken) {
        try {
            $auth->requireAuth(cookieGet($deadToken));
            throw new RuntimeException("{$label} session was accepted");
        } catch (HttpException $e) {
            check($e->status === 401 && $e->errorCode === 'UNAUTHENTICATED', "{$label} session returned an unexpected error");
        }
        check(expiresInSeconds($pdo, $deadToken) < 3601, "{$label} session expiry was extended");
    }
    check($auth->takeCookieRenewal() === null, 'cookie renewal reported for a rejected session');

    echo "Session sliding-expiry tests passed\n";
} finally {
    if ($userId !== null) {
        $pdo->prepare('DELETE FROM user_sessions WHERE user_id = :id')->execute([':id' => $userId]);
        $pdo->prepare('DELETE FROM users WHERE id = :id')->execute([':id' => $userId]);
    }
}
