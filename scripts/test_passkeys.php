<?php

declare(strict_types=1);

// Passkey sign-in: register discoverable WebAuthn credentials, sign in with one
// Face ID prompt, re-authenticate, and remove them. Uses a software
// authenticator so the real webauthn-lib ceremony checks run end to end.

if (getenv('PRIVACY_PARITY_TEST') !== '1') {
    fwrite(STDOUT, "Skipping passkey test: set PRIVACY_PARITY_TEST=1\n");
    exit(0);
}

$dsn = (string) getenv('DB_DSN');
if (!preg_match('/^mysql:.*dbname=([^;]+)/', $dsn, $match) || !str_ends_with($match[1], '_privacy_parity_test')) {
    fwrite(STDERR, "DB_DSN must point to the dedicated *_privacy_parity_test database\n");
    exit(2);
}

require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/support/SoftwareAuthenticator.php';

use App\Auth\AuthContext;
use App\Auth\AuthIdentityRepository;
use App\Auth\AuthMethodService;
use App\Auth\AuthService;
use App\Auth\GoogleTokenVerifier;
use App\Auth\InvitationAcceptance;
use App\Auth\InvitationRepository;
use App\Auth\PasskeyRepository;
use App\Auth\PasskeyService;
use App\Auth\PasswordCredentialRepository;
use App\Auth\SessionIssuer;
use App\Controllers\SessionController;
use App\Core\Config;
use App\Http\HttpException;
use App\Http\Request;
use App\Monitoring\StructuredLogger;
use App\Privacy\RecentAuthGuard;
use App\Security\AuditLogger;
use App\Security\WebAuthnRelyingParty;

putenv('WEBAUTHN_RP_ID=localhost');
putenv('SESSION_WEB_ALLOWED_ORIGINS=http://localhost:3000');
putenv('WEBAUTHN_ALLOWED_ORIGINS=http://localhost:3000');
putenv('WEBAUTHN_CHALLENGE_TTL_SECONDS=60');
putenv('PASSKEY_SIGNIN_CHALLENGE_TTL_SECONDS=300');

$pdo = new class($dsn, (string) getenv('DB_USER'), (string) getenv('DB_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]) extends PDO {
    public ?Closure $afterCommit = null;

    public function commit(): bool
    {
        $committed = parent::commit();
        $callback = $this->afterCommit;
        $this->afterCommit = null;
        if ($committed) {
            $callback?->__invoke();
        }
        return $committed;
    }
};
$pdo->exec("SET time_zone = '+00:00'");
$config = Config::load(dirname(__DIR__));
$userIds = [];

function check(bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); }
function fails(callable $fn, int $status, string $code, string $context): void
{
    try { $fn(); } catch (HttpException $e) {
        check($e->status === $status && $e->errorCode === $code, "{$context}: expected {$status} {$code}, got {$e->status} {$e->errorCode}");
        return;
    }
    throw new RuntimeException("{$context}: expected {$status} {$code}, but it succeeded");
}
function createUser(PDO $pdo, string $label, bool $withPassword = true): array
{
    $email = "passkey-{$label}-" . bin2hex(random_bytes(4)) . '@example.test';
    $pdo->prepare("INSERT INTO users (email, display_name, email_verified, role, is_active, financial_privacy_state) VALUES (:email, 'Passkey Test', 1, 'member', 1, 'encrypted')")->execute([':email' => $email]);
    $id = (int) $pdo->lastInsertId();
    if ($withPassword) {
        $pdo->prepare('INSERT INTO password_credentials (user_id, password_hash) VALUES (:id, :hash)')->execute([':id' => $id, ':hash' => password_hash('passkey-test-password', PASSWORD_DEFAULT)]);
    }
    return ['id' => $id, 'email' => $email];
}
function request(string $path, array $payload = [], array $cookies = [], array $headers = []): Request
{
    return new Request('POST', '/api/v1' . $path, (string) json_encode($payload), [], $cookies, [], [], $headers + ['User-Agent' => 'passkey-test', 'Origin' => 'http://localhost:3000', 'Content-Type' => 'application/json']);
}
/** Signs in through SessionIssuer and returns [AuthContext, Request factory with cookie + CSRF]. */
function signedIn(PDO $pdo, Config $config, int $userId): array
{
    $issued = (new SessionIssuer($pdo, $config))->create($userId, 'web', request('/auth/sessions/password'));
    $cookies = ['sid' => $issued['token'], 'sid_recent' => $issued['recent_auth']['token']];
    $headers = ['X-CSRF-Token' => $issued['csrf_token']];
    $ctx = (new AuthService($pdo, $config))->requireAuth(request('/me', [], $cookies, $headers));
    return [$ctx, $issued, fn(string $path, array $payload = []) => request($path, $payload, $cookies, $headers)];
}
function refreshCtx(PDO $pdo, Config $config, array $issued): AuthContext
{
    return (new AuthService($pdo, $config))->requireAuth(request('/me', [], ['sid' => $issued['token'], 'sid_recent' => $issued['recent_auth']['token']], ['X-CSRF-Token' => $issued['csrf_token']]));
}
function backdateAuth(PDO $pdo, string $sessionId): void
{
    $pdo->prepare("UPDATE user_sessions SET recent_auth_expires_at = '2000-01-01 00:00:00' WHERE session_id = :id")->execute([':id' => $sessionId]);
}
function body(App\Http\Response $response): array { return json_decode($response->body, true, 512, JSON_THROW_ON_ERROR); }

$service = new PasskeyService($pdo, $config, new PasskeyRepository($pdo), new WebAuthnRelyingParty($config), new RecentAuthGuard($config), new SessionIssuer($pdo, $config), new AuditLogger($pdo));
$issuer = new SessionIssuer($pdo, $config);
$audit = new AuditLogger($pdo);
$identities = new AuthIdentityRepository($pdo);
$passwords = new PasswordCredentialRepository($pdo);
$acceptance = new InvitationAcceptance($pdo, new InvitationRepository($pdo), $passwords, $identities, $audit, $issuer);
$sessions = new SessionController($pdo, new AuthService($pdo, $config), new GoogleTokenVerifier($config), $audit, $identities, $passwords, $acceptance, $issuer, $service);
$anon = request('/auth/sessions/passkey');

try {
    $alice = createUser($pdo, 'alice'); $userIds[] = $alice['id'];
    [$aliceCtx, $aliceIssued, $aliceRequest] = signedIn($pdo, $config, $alice['id']);
    $phone = new SoftwareAuthenticator();

    // 1. Registration needs an interactive, recently authenticated session.
    fails(fn() => $service->registrationOptions(new AuthContext(['id' => $alice['id'], 'role' => 'member'], 'system')), 403, 'SESSION_REQUIRED', 'non-session registration');
    backdateAuth($pdo, $aliceCtx->sessionId);
    fails(fn() => $service->registrationOptions(refreshCtx($pdo, $config, $aliceIssued)), 403, 'RECENT_AUTH_REQUIRED', 'stale-session registration');
    $pdo->prepare('UPDATE user_sessions SET recent_auth_expires_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 15 MINUTE) WHERE session_id = :id')->execute([':id' => $aliceCtx->sessionId]);
    $aliceCtx = refreshCtx($pdo, $config, $aliceIssued);

    // 2. Registration options: discoverable, user-verifying, no attestation, any authenticator, named by email.
    $options = $service->registrationOptions($aliceCtx);
    check(preg_match('/^pkc_[a-f0-9]{20}$/', (string) $options['challenge_id']) === 1, 'challenge id format');
    check(($options['authenticatorSelection']['residentKey'] ?? null) === 'required', 'resident key is not required');
    check(($options['authenticatorSelection']['userVerification'] ?? null) === 'required', 'user verification is not required');
    check(!isset($options['authenticatorSelection']['authenticatorAttachment']), 'registration is limited to one authenticator attachment');
    check(($options['attestation'] ?? 'none') === 'none', 'attestation is requested');
    check($options['user']['name'] === $alice['email'], 'user.name is not the email');
    check(strlen(SoftwareAuthenticator::b64decode($options['user']['id'])) === 32, 'user handle is not 32 random bytes');
    check(($options['excludeCredentials'] ?? []) === [], 'first registration excludes credentials');
    check($options['rp']['id'] === 'localhost', 'rp id');

    $created = $service->registrationComplete($aliceCtx, $aliceRequest('/me/passkeys/registration/complete'), ['challenge_id' => $options['challenge_id'], 'credential' => $phone->register($options), 'name' => '  iPhone  ']);
    check(preg_match('/^pk_[a-f0-9]{20}$/', $created['passkey_id']) === 1, 'passkey id format');
    check($created['name'] === 'iPhone' && $created['synced'] === true && $created['last_used_at'] === null, 'registered passkey shape: ' . json_encode($created));
    $listed = $service->list($aliceCtx);
    check($listed['passkeys'] === [$created] && $listed['max_passkeys'] === 10, 'registration response differs from saved passkey metadata');
    check(!str_contains(json_encode($listed), SoftwareAuthenticator::b64($phone->credentialId)), 'list exposes the credential id');

    // 3. Challenges are single-use and bound to the session; bad origins fail.
    fails(fn() => $service->registrationComplete($aliceCtx, $aliceRequest('/me/passkeys/registration/complete'), ['challenge_id' => $options['challenge_id'], 'credential' => $phone->register($options)]), 422, 'WEBAUTHN_CHALLENGE_INVALID', 'registration challenge reuse');
    $second = $service->registrationOptions($aliceCtx);
    check(count($second['excludeCredentials']) === 1 && $second['excludeCredentials'][0]['id'] === SoftwareAuthenticator::b64($phone->credentialId), 'existing passkey is not excluded');
    check($second['user']['id'] === $options['user']['id'], 'user handle changed between passkeys');
    fails(fn() => $service->registrationComplete($aliceCtx, $aliceRequest('/me/passkeys/registration/complete'), ['challenge_id' => $second['challenge_id'], 'credential' => $phone->register($second)]), 409, 'PASSKEY_ALREADY_REGISTERED', 'duplicate credential');
    check($service->list($aliceCtx) === $listed, 'duplicate registration changed the existing passkey');
    $laptop = new SoftwareAuthenticator('localhost', 'http://localhost:3000', false);
    $third = $service->registrationOptions($aliceCtx);
    fails(fn() => $service->registrationComplete($aliceCtx, $aliceRequest('/me/passkeys/registration/complete'), ['challenge_id' => $third['challenge_id'], 'credential' => $laptop->register($third, ['origin' => 'https://evil.example'])]), 422, 'WEBAUTHN_VERIFICATION_FAILED', 'registration from a foreign origin');
    [$aliceOtherCtx] = signedIn($pdo, $config, $alice['id']);
    $fourth = $service->registrationOptions($aliceCtx);
    fails(fn() => $service->registrationComplete($aliceOtherCtx, $anon, ['challenge_id' => $fourth['challenge_id'], 'credential' => $laptop->register($fourth)]), 422, 'WEBAUTHN_CHALLENGE_INVALID', 'registration challenge from another session');
    $fifth = $service->registrationOptions($aliceCtx);
    fails(fn() => $service->registrationComplete($aliceCtx, $anon, ['challenge_id' => $fifth['challenge_id'], 'credential' => $laptop->register($fifth), 'name' => str_repeat('n', 81)]), 422, 'VALIDATION_ERROR', 'over-long name');
    $sixth = $service->registrationOptions($aliceCtx);
    $laptopPasskey = $service->registrationComplete($aliceCtx, $anon, ['challenge_id' => $sixth['challenge_id'], 'credential' => $laptop->register($sixth)]);
    check($laptopPasskey['name'] === 'Passkey' && $laptopPasskey['synced'] === false, 'default name / device-bound passkey');

    // 4. Usernameless sign-in: one assertion creates a normal session (cookie for web).
    $signInOptions = $service->signInOptions();
    check(($signInOptions['allowCredentials'] ?? []) === [] && $signInOptions['userVerification'] === 'required' && $signInOptions['rpId'] === 'localhost', 'sign-in options are not discoverable/UV-required');
    check(($signInOptions['timeout'] ?? 0) === 300000, 'sign-in options timeout does not match the sign-in challenge TTL');
    $response = $service->signIn($anon, ['challenge_id' => $signInOptions['challenge_id'], 'credential' => $phone->assert($signInOptions)]);
    $signedIn = body($response);
    check($response->status === 200 && $signedIn['user']['id'] === (string) $alice['id'], 'passkey sign-in did not sign Alice in');
    check(str_starts_with($response->headers['Set-Cookie'][0] ?? '', 'sid=') && !isset($signedIn['session']['session_token']), 'web sign-in did not set the session cookie');
    $row = $pdo->prepare('SELECT signature_counter, last_used_at FROM passkey_credentials WHERE passkey_id = :id');
    $row->execute([':id' => $created['passkey_id']]);
    $state = $row->fetch();
    check((int) $state['signature_counter'] === $phone->counter() && $state['last_used_at'] !== null, 'counter / last_used_at not updated');
    $live = $pdo->prepare('SELECT user_id FROM user_sessions WHERE session_id = :id AND revoked_at IS NULL');
    $live->execute([':id' => $signedIn['session']['session_id']]);
    check((int) $live->fetchColumn() === $alice['id'], 'passkey session row missing');

    $nativeOptions = $service->signInOptions();
    $native = body($service->signIn($anon, ['challenge_id' => $nativeOptions['challenge_id'], 'credential' => $laptop->assert($nativeOptions), 'client_type' => 'native']));
    check(isset($native['session']['session_token']) && $native['user']['id'] === (string) $alice['id'], 'native passkey sign-in did not return a token');

    // 5. Sign-in failures are uniform 401s; every challenge is single use.
    fails(fn() => $service->signIn($anon, ['challenge_id' => $signInOptions['challenge_id'], 'credential' => $phone->assert($signInOptions)]), 401, 'UNAUTHENTICATED', 'replayed sign-in challenge');
    $expired = $service->signInOptions();
    $pdo->prepare('UPDATE passkey_challenges SET expires_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 SECOND) WHERE challenge_id = :id')->execute([':id' => $expired['challenge_id']]);
    fails(fn() => $service->signIn($anon, ['challenge_id' => $expired['challenge_id'], 'credential' => $phone->assert($expired)]), 401, 'UNAUTHENTICATED', 'expired sign-in challenge');
    foreach ([
        'foreign origin' => ['origin' => 'https://evil.example'],
        'foreign rp id' => ['rp_id' => 'evil.example'],
        'tampered signature' => ['tamper' => true],
        'no user verification' => ['no_uv' => true],
        'missing user handle' => ['user_handle' => ''],
        'mismatched user handle' => ['user_handle' => random_bytes(32)],
    ] as $context => $override) {
        $opts = $service->signInOptions();
        fails(fn() => $service->signIn($anon, ['challenge_id' => $opts['challenge_id'], 'credential' => $phone->assert($opts, $override)]), 401, 'UNAUTHENTICATED', $context);
        // A failed attempt still burns the challenge.
        fails(fn() => $service->signIn($anon, ['challenge_id' => $opts['challenge_id'], 'credential' => $phone->assert($opts)]), 401, 'UNAUTHENTICATED', $context . ' (retry on burned challenge)');
    }
    $regression = $service->signInOptions();
    (new ReflectionProperty(SoftwareAuthenticator::class, 'counter'))->setValue($phone, 0);
    fails(fn() => $service->signIn($anon, ['challenge_id' => $regression['challenge_id'], 'credential' => $phone->assert($regression)]), 401, 'UNAUTHENTICATED', 'signature counter regression (cloned authenticator)');
    (new ReflectionProperty(SoftwareAuthenticator::class, 'counter'))->setValue($phone, 100);
    $stranger = new SoftwareAuthenticator();
    $stranger->userHandle = random_bytes(32);
    $unknown = $service->signInOptions();
    fails(fn() => $service->signIn($anon, ['challenge_id' => $unknown['challenge_id'], 'credential' => $stranger->assert($unknown)]), 401, PasskeyService::NOT_RECOGNIZED, 'unregistered credential');
    $pdo->prepare('UPDATE users SET is_active = 0 WHERE id = :id')->execute([':id' => $alice['id']]);
    $inactive = $service->signInOptions();
    fails(fn() => $service->signIn($anon, ['challenge_id' => $inactive['challenge_id'], 'credential' => $phone->assert($inactive)]), 401, 'UNAUTHENTICATED', 'inactive user');
    $pdo->prepare('UPDATE users SET is_active = 1 WHERE id = :id')->execute([':id' => $alice['id']]);
    fails(fn() => $service->signIn($anon, ['challenge_id' => 'pkc_00000000000000000000', 'credential' => $phone->assert($service->signInOptions())]), 401, 'UNAUTHENTICATED', 'unknown challenge id');
    fails(fn() => $service->signIn($anon, ['challenge_id' => 'nope', 'credential' => []]), 422, 'VALIDATION_ERROR', 'malformed challenge id');
    $badClient = $service->signInOptions();
    fails(fn() => $service->signIn($anon, ['challenge_id' => $badClient['challenge_id'], 'credential' => $phone->assert($badClient), 'client_type' => 'kiosk']), 422, 'VALIDATION_ERROR', 'bad client type');

    // 6. Re-authentication with a passkey refreshes last_authenticated_at on this session only.
    $reauthOptions = $service->reauthOptions($aliceCtx);
    check(count($reauthOptions['allowCredentials']) === 2 && $reauthOptions['userVerification'] === 'required', 'reauth options do not list Alice\'s passkeys');
    backdateAuth($pdo, $aliceCtx->sessionId);
    $reauthed = $sessions->reauthenticate($aliceRequest('/auth/sessions/reauth', ['method' => 'passkey', 'challenge_id' => $reauthOptions['challenge_id'], 'credential' => $phone->assert($reauthOptions)]));
    check($reauthed->status === 200 && body($reauthed)['status'] === 'reauthenticated', 'passkey reauthentication failed');
    preg_match('/^sid_recent=([^;]+)/', $reauthed->headers['Set-Cookie'][0], $proof);
    $aliceIssued['recent_auth']['token'] = $proof[1];

    $fresh = $pdo->prepare('SELECT last_authenticated_at FROM user_sessions WHERE session_id = :id');
    $fresh->execute([':id' => $aliceCtx->sessionId]);
    check(strtotime((string) $fresh->fetchColumn() . ' UTC') >= time() - 5, 'reauthentication did not refresh last_authenticated_at');
    $aliceCtx = refreshCtx($pdo, $config, $aliceIssued);
    fails(fn() => $sessions->reauthenticate($aliceRequest('/auth/sessions/reauth', ['method' => 'passkey', 'challenge_id' => $reauthOptions['challenge_id'], 'credential' => $phone->assert($reauthOptions)])), 401, 'REAUTH_VERIFICATION_FAILED', 'replayed reauth challenge');
    $signInChallenge = $service->signInOptions();
    fails(fn() => $sessions->reauthenticate($aliceRequest('/auth/sessions/reauth', ['method' => 'passkey', 'challenge_id' => $signInChallenge['challenge_id'], 'credential' => $phone->assert($signInChallenge)])), 401, 'REAUTH_VERIFICATION_FAILED', 'sign-in challenge used for reauth');
    $otherSession = $service->reauthOptions($aliceOtherCtx);
    fails(fn() => $sessions->reauthenticate($aliceRequest('/auth/sessions/reauth', ['method' => 'passkey', 'challenge_id' => $otherSession['challenge_id'], 'credential' => $phone->assert($otherSession)])), 401, 'REAUTH_VERIFICATION_FAILED', 'reauth challenge from another session');

    $bob = createUser($pdo, 'bob'); $userIds[] = $bob['id'];
    [$bobCtx] = signedIn($pdo, $config, $bob['id']);
    fails(fn() => $service->reauthOptions($bobCtx), 409, 'PASSKEY_NOT_REGISTERED', 'reauth options without passkeys');
    $bobKey = new SoftwareAuthenticator();
    $bobOptions = $service->registrationOptions($bobCtx);
    check($bobOptions['user']['id'] !== $options['user']['id'], 'two users share a user handle');
    $bobPasskey = $service->registrationComplete($bobCtx, $anon, ['challenge_id' => $bobOptions['challenge_id'], 'credential' => $bobKey->register($bobOptions)]);
    $crossUser = $service->reauthOptions($aliceCtx);
    fails(fn() => $sessions->reauthenticate($aliceRequest('/auth/sessions/reauth', ['method' => 'passkey', 'challenge_id' => $crossUser['challenge_id'], 'credential' => $bobKey->assert($crossUser)])), 401, 'REAUTH_VERIFICATION_FAILED', 'reauth with another user\'s passkey');
    $bobSignIn = $service->signInOptions();
    check(body($service->signIn($anon, ['challenge_id' => $bobSignIn['challenge_id'], 'credential' => $bobKey->assert($bobSignIn)]))['user']['id'] === (string) $bob['id'], 'each passkey signs in its own user');

    // 7. Removal needs recent auth, is scoped to the owner, and stops sign-in.
    fails(fn() => $service->delete($aliceCtx, $anon, $bobPasskey['passkey_id']), 404, 'PASSKEY_NOT_FOUND', 'deleting another user\'s passkey');
    backdateAuth($pdo, $aliceCtx->sessionId);
    fails(fn() => $service->delete(refreshCtx($pdo, $config, $aliceIssued), $anon, $created['passkey_id']), 403, 'RECENT_AUTH_REQUIRED', 'stale-session delete');
    $pdo->prepare('UPDATE user_sessions SET recent_auth_expires_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 15 MINUTE) WHERE session_id = :id')->execute([':id' => $aliceCtx->sessionId]);
    $aliceCtx = refreshCtx($pdo, $config, $aliceIssued);
    $service->delete($aliceCtx, $aliceRequest('/me/passkeys'), $created['passkey_id']);
    fails(fn() => $service->delete($aliceCtx, $anon, $created['passkey_id']), 404, 'PASSKEY_NOT_FOUND', 'deleting twice');
    $afterDelete = $service->signInOptions();
    fails(fn() => $service->signIn($anon, ['challenge_id' => $afterDelete['challenge_id'], 'credential' => $phone->assert($afterDelete)]), 401, PasskeyService::NOT_RECOGNIZED, 'sign-in with a removed passkey');
    check(count($service->list($aliceCtx)['passkeys']) === 1, 'list after removal');

    // A removal immediately after commit must not turn the completed registration into a 500.
    $newKey = new SoftwareAuthenticator();
    $newOptions = $service->registrationOptions($bobCtx);
    $passkeys = new PasskeyRepository($pdo);
    $removedId = null;
    $pdo->afterCommit = static function () use ($passkeys, $bob, $newKey, &$removedId): void {
        $registered = $passkeys->findByCredentialId($newKey->credentialId);
        check($registered !== null, 'registration did not commit before concurrent removal');
        $removedId = (string) $registered['passkey_id'];
        check($passkeys->delete($bob['id'], $removedId), 'could not simulate removal after registration commit');
    };
    $registered = $service->registrationComplete($bobCtx, $anon, ['challenge_id' => $newOptions['challenge_id'], 'credential' => $newKey->register($newOptions)]);
    check($registered['passkey_id'] === $removedId && $passkeys->findByCredentialId($newKey->credentialId) === null, 'registration did not preserve its committed response after removal');

    // 8. Cap of 10 passkeys per user.
    $carol = createUser($pdo, 'carol'); $userIds[] = $carol['id'];
    [$carolCtx] = signedIn($pdo, $config, $carol['id']);
    for ($i = 0; $i < PasskeyService::MAX_PER_USER; $i++) {
        $key = new SoftwareAuthenticator();
        $opts = $service->registrationOptions($carolCtx);
        $service->registrationComplete($carolCtx, $anon, ['challenge_id' => $opts['challenge_id'], 'credential' => $key->register($opts)]);
    }
    fails(fn() => $service->registrationOptions($carolCtx), 409, 'PASSKEY_LIMIT_REACHED', 'eleventh passkey');

    // 9. Add-on rule: passkeys are not sign-in methods and never satisfy LAST_AUTH_METHOD.
    $methods = new AuthMethodService($pdo, new AuthIdentityRepository($pdo), new PasswordCredentialRepository($pdo), new StructuredLogger($config));
    check($methods->countForUser($alice['id']) === 1, 'passkeys are counted as auth methods');
    check(array_map(static fn($m) => $m->type, $methods->listForUser($alice['id'])) === ['password'], 'passkeys appear in /me/auth-methods');
    fails(fn() => $methods->removePassword($alice['id']), 409, 'LAST_AUTH_METHOD', 'password removed while only a passkey remains');

    // 10. Audit trail: events recorded, no credential bytes, handles or challenges.
    $audit = $pdo->prepare("SELECT action, metadata FROM audit_logs WHERE actor_user_id = :id AND (action LIKE 'passkey.%' OR action IN ('session.passkey_signin', 'session.reauthenticated'))");
    $audit->execute([':id' => $alice['id']]);
    $events = $audit->fetchAll();
    $actions = array_values(array_unique(array_column($events, 'action')));
    sort($actions);
    check($actions === ['passkey.registered', 'passkey.removed', 'session.passkey_signin', 'session.reauthenticated'], 'missing passkey audit events: ' . json_encode($actions));
    foreach ($events as $event) {
        foreach ([SoftwareAuthenticator::b64($phone->credentialId), SoftwareAuthenticator::b64($laptop->credentialId), $options['user']['id'], $options['challenge'], 'credential'] as $secret) {
            check(!str_contains((string) $event['metadata'], $secret), 'audit metadata contains credential material');
        }
    }

    echo "Passkey tests passed\n";
} finally {
    foreach ($userIds as $id) {
        foreach (['audit_logs' => 'actor_user_id', 'passkey_challenges' => 'user_id', 'passkey_credentials' => 'user_id', 'user_sessions' => 'user_id', 'password_credentials' => 'user_id'] as $table => $column) {
            $pdo->prepare("DELETE FROM {$table} WHERE {$column} = :id")->execute([':id' => $id]);
        }
        $pdo->prepare('DELETE FROM users WHERE id = :id')->execute([':id' => $id]);
    }
}
