<?php

declare(strict_types=1);

if (getenv('PRIVACY_PARITY_TEST') !== '1') {
    fwrite(STDOUT, "Skipping session reauthentication test: set PRIVACY_PARITY_TEST=1\n");
    exit(0);
}

$dsn = (string) getenv('DB_DSN');
if (!preg_match('/^mysql:.*dbname=([^;]+)/', $dsn, $match) || !str_ends_with($match[1], '_privacy_parity_test')) {
    fwrite(STDERR, "DB_DSN must point to the dedicated *_privacy_parity_test database\n");
    exit(2);
}

require __DIR__ . '/../src/bootstrap.php';
putenv('SESSION_WEB_ALLOWED_ORIGINS=http://localhost:3000');

use App\Auth\InvitationAcceptance;
use App\Auth\InvitationRepository;
use App\Auth\SessionIssuer;
use App\Controllers\PasswordResetController;
use App\Controllers\SessionController;
use App\Auth\AuthService;
use App\Auth\GoogleTokenVerifier;
use App\Auth\AuthIdentityRepository;
use App\Auth\PasswordCredentialRepository;
use App\Core\Config;
use App\Database\Connection;
use App\Http\HttpException;
use App\Http\Request;
use App\Mail\Mailer;
use App\Security\AuditLogger;
use App\Support\Str;

$pdo = new class($dsn, (string) getenv('DB_USER'), (string) getenv('DB_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]) extends PDO {
    public ?Closure $beforeTransaction = null;

    public function beginTransaction(): bool
    {
        $callback = $this->beforeTransaction;
        $this->beforeTransaction = null;
        $callback?->__invoke();
        return parent::beginTransaction();
    }
};
$config = Config::load(dirname(__DIR__));
$suffix = bin2hex(random_bytes(6));
$email = "reauth-{$suffix}@example.test";
$password = 'reauth-test-password';
$deviceId = "dev-reauth-{$suffix}";
$sessionId = "ses-reauth-{$suffix}";
$sessionSecret = Str::randomHex(20);
$sessionToken = $sessionId . '.' . $sessionSecret;
$csrfToken = 'reauth-csrf-' . $suffix;
$userId = null;

function requestFor(string $token, string $csrfToken, array $payload): Request
{
    return new Request(
        'POST',
        '/auth/sessions/reauth',
        (string) json_encode($payload),
        [],
        ['sid' => $token],
        [],
        [],
        ['X-CSRF-Token' => $csrfToken, 'User-Agent' => 'reauth-contract-test']
    );
}

try {
    $insertUser = $pdo->prepare("INSERT INTO users (email, display_name, email_verified, role, is_active, financial_privacy_state) VALUES (:email, 'Reauth Test', 1, 'member', 1, 'encrypted')");
    $hash = password_hash($password, PASSWORD_DEFAULT);
    $insertUser->execute([':email' => $email]);
    $userId = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO password_credentials (user_id, password_hash) VALUES (:user_id, :password_hash)')->execute([':user_id' => $userId, ':password_hash' => $hash]);
    $insertSession = $pdo->prepare("INSERT INTO user_sessions (session_id, user_id, device_id, session_secret_hash, csrf_token_hash, client_type, user_agent, created_at, expires_at) VALUES (:session_id, :user_id, :device_id, :secret_hash, :csrf_hash, :client_type, 'reauth-contract-test', UTC_TIMESTAMP(), DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR))");
    $insertSession->execute([
        ':session_id' => $sessionId,
        ':user_id' => $userId,
        ':device_id' => $deviceId,
        ':secret_hash' => Str::hashSha256($sessionSecret),
        ':csrf_hash' => Str::hashSha256($csrfToken),
        ':client_type' => 'web',
    ]);

    $audit = new AuditLogger($pdo);
    $identities = new AuthIdentityRepository($pdo);
    $passwords = new PasswordCredentialRepository($pdo);
    $issuer = new SessionIssuer($pdo, $config);
    $application = new SessionController(
        $pdo,
        new AuthService($pdo, $config),
        new GoogleTokenVerifier($config),
        $audit,
        $identities,
        $passwords,
        new InvitationAcceptance($pdo, new InvitationRepository($pdo), $passwords, $identities, $audit, $issuer),
        $issuer
    );

    try {
        $application->reauthenticate(requestFor($sessionToken, '', ['method' => 'password', 'password' => $password]));
        throw new RuntimeException('cookie reauthentication without CSRF was accepted');
    } catch (HttpException $e) {
        if ($e->status !== 403 || $e->errorCode !== 'FORBIDDEN') throw $e;
    }

    try {
        $application->reauthenticate(requestFor($sessionToken, $csrfToken, ['method' => 'password', 'password' => 'wrong-password']));
        throw new RuntimeException('wrong password was accepted');
    } catch (HttpException $e) {
        if ($e->status !== 401 || $e->errorCode !== 'REAUTH_VERIFICATION_FAILED') throw $e;
    }

    try {
        $application->reauthenticate(requestFor($sessionToken, $csrfToken, ['method' => 'google', 'google_id_token' => 'unused']));
        throw new RuntimeException('reauthentication with a method the account does not have was accepted');
    } catch (HttpException $e) {
        if ($e->status !== 422 || $e->errorCode !== 'VALIDATION_ERROR') throw $e;
    }

    // Reauthentication keeps the main session and issues separate recent-auth proof.
    $backdated = '2000-01-01 00:00:00';
    $backdate = $pdo->prepare('UPDATE user_sessions SET last_authenticated_at = :backdated WHERE session_id = :session_id');
    $backdate->execute([':backdated' => $backdated, ':session_id' => $sessionId]);
    $sessionState = $pdo->prepare('SELECT last_authenticated_at, revoked_at FROM user_sessions WHERE session_id = :session_id');

    $response = $application->reauthenticate(requestFor($sessionToken, $csrfToken, ['method' => 'password', 'password' => $password]));
    if ($response->status !== 200 || json_decode($response->body, true) !== ['status' => 'reauthenticated']) throw new RuntimeException('password reauthentication returned an unexpected response');
    $cookies = $response->headers['Set-Cookie'] ?? [];
    if (count($cookies) !== 1 || !str_starts_with($cookies[0], 'sid_recent=')) throw new RuntimeException('reauthentication must issue only the proof cookie');

    $sessionState->execute([':session_id' => $sessionId]);
    $state = $sessionState->fetch();
    if (!is_array($state) || in_array($state['last_authenticated_at'], [null, $backdated], true) || $state['revoked_at'] !== null) throw new RuntimeException('reauthentication did not refresh last_authenticated_at on the live session');

    $audit = $pdo->prepare("SELECT metadata FROM audit_logs WHERE actor_user_id = :user_id AND action = 'session.reauthenticated' AND target_type = 'session' AND target_id = :session_id");
    $audit->execute([':user_id' => $userId, ':session_id' => $sessionId]);
    $auditRow = $audit->fetch();
    if (!is_array($auditRow) || (json_decode((string) $auditRow['metadata'], true)['method'] ?? null) !== 'password') throw new RuntimeException('reauthentication was not audited with its method');

    // Regression: reauthenticating again within the same second must still succeed.
    // Six back-to-back calls (each well under a second) always include a same-second pair.
    for ($i = 1; $i <= 6; $i++) {
        $again = $application->reauthenticate(requestFor($sessionToken, $csrfToken, ['method' => 'password', 'password' => $password]));
        if ($again->status !== 200) throw new RuntimeException("back-to-back reauthentication #{$i} failed");
    }

    $pdo->prepare('UPDATE user_sessions SET revoked_at = UTC_TIMESTAMP() WHERE session_id = :session_id')->execute([':session_id' => $sessionId]);
    try {
        $application->reauthenticate(requestFor($sessionToken, $csrfToken, ['method' => 'password', 'password' => $password]));
        throw new RuntimeException('revoked session was accepted');
    } catch (HttpException $e) {
        if ($e->status !== 401 || $e->errorCode !== 'UNAUTHENTICATED') throw $e;
    }

    $nativeSessionId = "ses-native-{$suffix}";
    $nativeSecret = Str::randomHex(20);
    $nativeToken = $nativeSessionId . '.' . $nativeSecret;
    $insertSession->execute([
        ':session_id' => $nativeSessionId,
        ':user_id' => $userId,
        ':device_id' => $deviceId,
        ':secret_hash' => Str::hashSha256($nativeSecret),
        ':csrf_hash' => Str::hashSha256('unused-native-csrf'),
        ':client_type' => 'native',
    ]);
    $nativeRequest = new Request(
        'POST',
        '/auth/sessions/reauth',
        (string) json_encode(['method' => 'password', 'password' => $password]),
        [],
        [],
        [],
        [],
        ['Authorization' => 'Session ' . $nativeToken, 'User-Agent' => 'reauth-native-contract-test']
    );
    $backdate->execute([':backdated' => $backdated, ':session_id' => $nativeSessionId]);
    $nativeResponse = $application->reauthenticate($nativeRequest);
    $nativeBody = json_decode($nativeResponse->body, true);
    if ($nativeResponse->status !== 200 || ($nativeBody['status'] ?? '') !== 'reauthenticated'
        || empty($nativeBody['recent_auth_token']) || isset($nativeResponse->headers['Set-Cookie'])) {
        throw new RuntimeException('native reauthentication returned an unexpected response');
    }
    $sessionState->execute([':session_id' => $nativeSessionId]);
    $nativeState = $sessionState->fetch();
    if (!is_array($nativeState) || in_array($nativeState['last_authenticated_at'], [null, $backdated], true) || $nativeState['revoked_at'] !== null) throw new RuntimeException('native reauthentication did not refresh its session');

    echo "Session reauthentication contract tests passed\n";

    // Commit a reset on another connection before a verified sign-in can issue a session.
    $resetToken = Str::randomHex(24);
    $newPassword = 'reauth-replacement-password';
    $pdo->prepare(
        'INSERT INTO password_reset_requests (request_id, user_id, reset_token_hash, expires_at)
         VALUES (:request_id, :user_id, :hash, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR))'
    )->execute([':request_id' => Str::randomId('prr'), ':user_id' => $userId, ':hash' => Str::hashSha256($resetToken)]);

    $resetConnection = Connection::make($config);
    $reset = new PasswordResetController($resetConnection, new Mailer($config), $config, new AuditLogger($resetConnection), new PasswordCredentialRepository($resetConnection));
    $pdo->beforeTransaction = static function () use ($reset, $resetToken, $newPassword): void {
        $body = json_encode(['reset_token' => $resetToken, 'password' => $newPassword], JSON_THROW_ON_ERROR);
        $response = $reset->confirm(new Request('POST', '/api/v1/auth/password-reset/confirm', $body, [], [], [], [], []));
        if ($response->status !== 200) throw new RuntimeException('Test password reset did not complete');
    };
    $signIn = static function (string $password) use ($application, $email): App\Http\Response {
        $body = json_encode(['email' => $email, 'password' => $password, 'client_type' => 'native'], JSON_THROW_ON_ERROR);
        return $application->passwordSignIn(new Request('POST', '/api/v1/auth/sessions/password', $body, [], [], [], [], ['Origin' => 'http://localhost:3000', 'Content-Type' => 'application/json']));
    };
    try {
        $signIn($password);
        throw new RuntimeException('Sign-in issued a session with a superseded password');
    } catch (HttpException $e) {
        if ($e->status !== 401 || $e->errorCode !== 'UNAUTHENTICATED') throw $e;
    }
    $activeSessions = $pdo->prepare('SELECT COUNT(*) FROM user_sessions WHERE user_id = :user_id AND revoked_at IS NULL');
    $activeSessions->execute([':user_id' => $userId]);
    if ((int) $activeSessions->fetchColumn() !== 0) throw new RuntimeException('Password reset left a live session');
    $signedIn = $signIn($newPassword);
    if ($signedIn->status !== 200 || empty(json_decode($signedIn->body, true)['session']['session_token'])) {
        throw new RuntimeException('Sign-in with the replacement password did not issue a native session');
    }
    echo "Password reset and sign-in ordering tests passed\n";
} finally {
    if ($userId !== null) {
        $pdo->prepare('DELETE FROM audit_logs WHERE actor_user_id = :user_id')->execute([':user_id' => $userId]);
        $pdo->prepare('DELETE FROM password_reset_requests WHERE user_id = :user_id')->execute([':user_id' => $userId]);
        $pdo->prepare('DELETE FROM user_sessions WHERE user_id = :user_id')->execute([':user_id' => $userId]);
        $pdo->prepare('DELETE FROM password_credentials WHERE user_id = :user_id')->execute([':user_id' => $userId]);
        $pdo->prepare('DELETE FROM users WHERE id = :user_id')->execute([':user_id' => $userId]);
    }
}
