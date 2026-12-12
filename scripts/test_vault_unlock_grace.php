<?php

declare(strict_types=1);

// Vault unlock grace: the server half of a split key that lets a client reopen
// its Vault after a reload without Quick Unlock, for a server-enforced window
// (10 minutes idle, 12 hours maximum), bound to a live session.

if (getenv('PRIVACY_PARITY_TEST') !== '1') {
    fwrite(STDOUT, "Skipping vault unlock grace test: set PRIVACY_PARITY_TEST=1\n");
    exit(0);
}

$dsn = (string) getenv('DB_DSN');
if (!preg_match('/^mysql:.*dbname=([^;]+)/', $dsn, $match) || !str_ends_with($match[1], '_privacy_parity_test')) {
    fwrite(STDERR, "DB_DSN must point to the dedicated *_privacy_parity_test database\n");
    exit(2);
}

require __DIR__ . '/../src/bootstrap.php';

use App\Auth\AuthContext;
use App\Core\Config;
use App\Devices\DeviceLifecycleService;
use App\Http\HttpException;
use App\Http\Request;
use App\Privacy\FinancialPrivacyStateService;
use App\Privacy\QuickUnlockRepository;
use App\Privacy\RecentAuthGuard;
use App\Privacy\UnlockGraceRepository;
use App\Privacy\UnlockGraceService;
use App\Privacy\VaultCryptoProfile;
use App\Privacy\VaultRepository;
use App\Privacy\VaultService;
use App\Security\AuditLogger;
use App\Support\Str;

$pdo = new PDO($dsn, (string) getenv('DB_USER'), (string) getenv('DB_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
$pdo->exec("SET time_zone = '+00:00'");
$suffix = bin2hex(random_bytes(6));
$userIds = [];

function check(bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); }
function b64url(string $bytes): string { return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '='); }
function unavailable(callable $fn, string $context): void
{
    try { $fn(); } catch (HttpException $e) {
        check($e->status === 404 && $e->errorCode === UnlockGraceService::UNAVAILABLE, "{$context}: expected 404 UNLOCK_GRACE_UNAVAILABLE, got {$e->status} {$e->errorCode}");
        return;
    }
    throw new RuntimeException("{$context}: expected UNLOCK_GRACE_UNAVAILABLE");
}
function config(array $overrides = []): Config
{
    foreach (['VAULT_UNLOCK_GRACE_IDLE_SECONDS' => '600', 'VAULT_UNLOCK_GRACE_MAX_HOURS' => '12'] as $key => $default) putenv($key . '=' . ($overrides[$key] ?? $default));
    return Config::load(dirname(__DIR__));
}
function graceService(PDO $pdo, array $overrides = []): UnlockGraceService
{
    return new UnlockGraceService(config($overrides), new FinancialPrivacyStateService($pdo), new VaultRepository($pdo), new UnlockGraceRepository($pdo), new AuditLogger($pdo));
}
function createUser(PDO $pdo, string $label, string $state = 'encrypted'): int
{
    $pdo->prepare("INSERT INTO users (email, display_name, email_verified, role, is_active, financial_privacy_state) VALUES (:email, 'Unlock Grace Test', 1, 'member', 1, :state)")
        ->execute([':email' => "grace-{$label}-" . bin2hex(random_bytes(4)) . '@example.test', ':state' => $state]);
    return (int) $pdo->lastInsertId();
}
function createVault(PDO $pdo, int $userId): void
{
    (new VaultRepository($pdo))->create($userId, 'vault_' . bin2hex(random_bytes(8)), [
        'crypto_profile_version' => 1, 'passphrase_kdf' => 'PBKDF2', 'passphrase_kdf_hash' => 'SHA-256', 'passphrase_kdf_iterations' => VaultCryptoProfile::KDF_ITERATIONS,
        'passphrase_wrap_algorithm' => 'AES-KW', 'passphrase_kdf_salt' => str_repeat('s', 32), 'passphrase_wrapped_vault_key' => str_repeat('p', 40),
        'recovery_wrap_algorithm' => 'AES-KW', 'recovery_wrapped_vault_key' => str_repeat('r', 40),
    ]);
}
/** Inserts a live session and returns an AuthContext for it. */
function session(PDO $pdo, int $userId, string $deviceId): AuthContext
{
    $sessionId = Str::randomId('ses');
    $pdo->prepare("INSERT INTO user_sessions (session_id, user_id, device_id, session_secret_hash, csrf_token_hash, client_type, user_agent, last_seen_at, last_authenticated_at, expires_at)
                   VALUES (:session_id, :user_id, :device_id, :secret, :csrf, 'web', 'unlock-grace-test', UTC_TIMESTAMP(), UTC_TIMESTAMP(), DATE_ADD(UTC_TIMESTAMP(), INTERVAL 7 DAY))")
        ->execute([':session_id' => $sessionId, ':user_id' => $userId, ':device_id' => $deviceId, ':secret' => Str::hashSha256(Str::randomHex(20)), ':csrf' => Str::hashSha256(Str::randomHex(20))]);
    return new AuthContext(['id' => $userId, 'role' => 'member', 'session_last_authenticated_at' => gmdate('Y-m-d H:i:s')], 'session', $sessionId, 'cookie', $deviceId);
}
function graceRows(PDO $pdo, int $userId): int
{
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM vault_unlock_grace_keys WHERE user_id = :user_id');
    $stmt->execute([':user_id' => $userId]);
    return (int) $stmt->fetchColumn();
}
function age(PDO $pdo, string $graceId, string $column, string $interval): void
{
    $pdo->prepare("UPDATE vault_unlock_grace_keys SET {$column} = DATE_SUB(UTC_TIMESTAMP(), INTERVAL {$interval}) WHERE grace_id = :grace_id")->execute([':grace_id' => $graceId]);
}

/** Age the test grace after activity is written, before the final validity read. */
final class GraceExpiryDuringRefresh extends PDOStatement
{
    protected function __construct(private readonly PDO $connection, private readonly string $graceId)
    {
    }

    public function execute(?array $params = null): bool
    {
        $executed = parent::execute($params);
        if (str_starts_with($this->queryString, 'UPDATE vault_unlock_grace_keys') && str_contains($this->queryString, 'last_active_at = UTC_TIMESTAMP()')) {
            age($this->connection, $this->graceId, 'created_at', '13 HOUR');
        }
        return $executed;
    }
}

$request = new Request('POST', '/api/v1/me/vault/unlock-grace', '', [], [], [], [], ['User-Agent' => 'unlock-grace-test']);

try {
    $userId = createUser($pdo, 'owner'); $userIds[] = $userId;
    createVault($pdo, $userId);
    $service = graceService($pdo);
    $deviceA = 'dev_grace_a_' . $suffix;
    $phone = session($pdo, $userId, $deviceA);

    // 1. Create issues a 32-byte key, a grace id, the idle timeout, and an expiry no later than idle allows.
    $created = $service->create($phone, $request);
    check(preg_match('/^grace_[a-f0-9]{20}$/', $created['grace_id']) === 1, 'grace id format');
    $padded = strtr($created['grace_key'], '-_', '+/');
    $key = base64_decode($padded . str_repeat('=', (4 - strlen($padded) % 4) % 4), true);
    check(is_string($key) && strlen($key) === 32, 'grace key is not 32 bytes');
    check($created['idle_timeout_seconds'] === 600, 'idle timeout is not 10 minutes');
    $expiresIn = strtotime($created['expires_at']) - time();
    check(preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $created['expires_at']) === 1 && $expiresIn > 590 && $expiresIn <= 601, 'expires_at is not ~10 minutes out: ' . $created['expires_at']);

    // 2. Redeem returns the same key; activity keeps it alive.
    $redeemed = $service->redeem($phone, $request, $created['grace_id']);
    check($redeemed['grace_key'] === $created['grace_key'] && $redeemed['grace_id'] === $created['grace_id'], 'redeem did not return the issued key');
    age($pdo, $created['grace_id'], 'last_active_at', '9 MINUTE');
    $service->activity($phone, $created['grace_id']);
    check($service->redeem($phone, $request, $created['grace_id'])['grace_key'] === $created['grace_key'], 'activity did not restart the idle timeout');

    // 3. Idle timeout: 11 minutes away ends the grace and forgets it.
    age($pdo, $created['grace_id'], 'last_active_at', '11 MINUTE');
    unavailable(fn() => $service->redeem($phone, $request, $created['grace_id']), 'idle grace');
    check(graceRows($pdo, $userId) === 0, 'idle grace was not deleted');
    unavailable(fn() => $service->activity($phone, $created['grace_id']), 'activity on a forgotten grace');

    // 4. Maximum age: 13 hours after unlock, even if active.
    $old = $service->create($phone, $request);
    age($pdo, $old['grace_id'], 'created_at', '13 HOUR');
    unavailable(fn() => $service->activity($phone, $old['grace_id']), 'grace past maximum age');

    $boundary = $service->create($phone, $request);
    $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [GraceExpiryDuringRefresh::class, [$pdo, $boundary['grace_id']]]);
    try {
        unavailable(fn() => $service->redeem($phone, $request, $boundary['grace_id']), 'grace expires during refresh');
        check(graceRows($pdo, $userId) === 0, 'grace that expired during refresh was not deleted');
    } finally {
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
    }

    // 5. A new unlock replaces this session's previous grace.
    $first = $service->create($phone, $request);
    $second = $service->create($phone, $request);
    check($first['grace_key'] !== $second['grace_key'], 'replacement reused the key');
    unavailable(fn() => $service->redeem($phone, $request, $first['grace_id']), 'replaced grace');
    check($service->redeem($phone, $request, $second['grace_id'])['grace_key'] === $second['grace_key'], 'current grace stopped working after replacement');
    check(graceRows($pdo, $userId) === 1, 'more than one grace per session');

    // 6. Bound to its session: the same user's other session and other users cannot redeem it.
    $laptop = session($pdo, $userId, 'dev_grace_b_' . $suffix);
    unavailable(fn() => $service->redeem($laptop, $request, $second['grace_id']), 'grace redeemed from another session');
    check($service->redeem($phone, $request, $second['grace_id'])['grace_key'] === $second['grace_key'], 'a foreign attempt destroyed the owner grace');
    $otherUser = createUser($pdo, 'other'); $userIds[] = $otherUser;
    createVault($pdo, $otherUser);
    unavailable(fn() => $service->redeem(session($pdo, $otherUser, 'dev_grace_c_' . $suffix), $request, $second['grace_id']), 'grace redeemed by another user');
    unavailable(fn() => $service->redeem($phone, $request, 'not-a-grace-id'), 'malformed grace id');

    // 7. Session revocation or expiry ends the grace (sign-out, password reset, account deletion use this path).
    $pdo->prepare('UPDATE user_sessions SET revoked_at = UTC_TIMESTAMP() WHERE session_id = :id')->execute([':id' => $phone->sessionId]);
    unavailable(fn() => $service->redeem($phone, $request, $second['grace_id']), 'grace on a revoked session');
    $tablet = session($pdo, $userId, 'dev_grace_d_' . $suffix);
    $tabletGrace = $service->create($tablet, $request);
    $pdo->prepare('UPDATE user_sessions SET expires_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 MINUTE) WHERE session_id = :id')->execute([':id' => $tablet->sessionId]);
    unavailable(fn() => $service->redeem($tablet, $request, $tabletGrace['grace_id']), 'grace on an expired session');

    // 8. "Lock now" revokes; it is idempotent.
    $laptopGrace = $service->create($laptop, $request);
    $service->revoke($laptop, $request);
    $service->revoke($laptop, $request);
    unavailable(fn() => $service->redeem($laptop, $request, $laptopGrace['grace_id']), 'revoked grace');

    // 9. A Vault passphrase or recovery change ends every grace for the user, on every device.
    $vaultService = new VaultService($pdo, new VaultRepository($pdo), new FinancialPrivacyStateService($pdo), new RecentAuthGuard(config()), new AuditLogger($pdo), new UnlockGraceRepository($pdo));
    $graceA = $service->create($laptop, $request);
    $desktop = session($pdo, $userId, 'dev_grace_e_' . $suffix);
    $graceB = $service->create($desktop, $request);
    $vaultService->replacePassphrase($laptop, ['passphrase_wrap' => ['kdf' => 'PBKDF2', 'kdf_hash' => 'SHA-256', 'iterations' => VaultCryptoProfile::KDF_ITERATIONS, 'salt' => b64url(str_repeat('t', 32)), 'wrap_algorithm' => 'AES-KW', 'wrapped_vault_key' => b64url(str_repeat('q', 40))]], $request);
    unavailable(fn() => $service->redeem($laptop, $request, $graceA['grace_id']), 'grace after passphrase change (same device)');
    unavailable(fn() => $service->redeem($desktop, $request, $graceB['grace_id']), 'grace after passphrase change (other device)');
    $graceC = $service->create($desktop, $request);
    $vaultService->replaceRecovery($desktop, ['recovery_wrap' => ['wrap_algorithm' => 'AES-KW', 'wrapped_vault_key' => b64url(str_repeat('w', 40))]], $request);
    unavailable(fn() => $service->redeem($desktop, $request, $graceC['grace_id']), 'grace after recovery change');

    // 10. Removing a device ends its grace.
    $graceD = $service->create($desktop, $request);
    (new DeviceLifecycleService($pdo, new QuickUnlockRepository($pdo), new AuditLogger($pdo), new UnlockGraceRepository($pdo)))->remove($laptop, $request, $desktop->deviceId);
    unavailable(fn() => $service->redeem($desktop, $request, $graceD['grace_id']), 'grace after device removal');

    // 11. Disabled by configuration: every endpoint answers unavailable.
    $kiosk = session($pdo, $userId, 'dev_grace_f_' . $suffix);
    unavailable(fn() => graceService($pdo, ['VAULT_UNLOCK_GRACE_IDLE_SECONDS' => '0'])->create($kiosk, $request), 'create while disabled');

    // 12. Interactive sessions on encrypted accounts with a Vault only.
    try { $service->create(new AuthContext(['id' => $userId, 'role' => 'member'], 'system'), $request); throw new RuntimeException('non-session caller was accepted'); }
    catch (HttpException $e) { check($e->status === 403 && $e->errorCode === 'SESSION_REQUIRED', 'non-session caller error'); }
    $newcomer = createUser($pdo, 'setup', 'vault_setup_required'); $userIds[] = $newcomer;
    try { $service->create(session($pdo, $newcomer, 'dev_grace_g_' . $suffix), $request); throw new RuntimeException('vault_setup_required account was accepted'); }
    catch (HttpException $e) { check($e->status === 409 && $e->errorCode === 'PRIVACY_STATE_CONFLICT', 'vault_setup_required error'); }

    // 13. Audit trail records grace events without key material.
    $audit = $pdo->prepare("SELECT action, metadata FROM audit_logs WHERE actor_user_id = :user_id AND action LIKE 'vault.unlock_grace.%'");
    $audit->execute([':user_id' => $userId]);
    $events = $audit->fetchAll();
    $actions = array_unique(array_column($events, 'action'));
    sort($actions);
    check($actions === ['vault.unlock_grace.created', 'vault.unlock_grace.redeemed', 'vault.unlock_grace.revoked'], 'missing unlock grace audit events: ' . json_encode($actions));
    foreach ($events as $event) {
        foreach ([$created['grace_key'], $second['grace_key'], 'grace_key'] as $secret) check(!str_contains((string) $event['metadata'], $secret), 'audit metadata contains key material');
    }

    echo "Vault unlock grace tests passed\n";
} finally {
    foreach ($userIds as $id) {
        foreach (['audit_logs' => 'actor_user_id', 'vault_unlock_grace_keys' => 'user_id', 'vault_quick_unlock_credentials' => 'user_id', 'user_sessions' => 'user_id', 'user_financial_vaults' => 'user_id'] as $table => $column) {
            $pdo->prepare("DELETE FROM {$table} WHERE {$column} = :id")->execute([':id' => $id]);
        }
        $pdo->prepare('DELETE FROM users WHERE id = :id')->execute([':id' => $id]);
    }
}
