<?php

declare(strict_types=1);

// Google sign-in through the real GoogleTokenVerifier (self-signed test
// certificate in a temporary certificate cache): linked sign-in, invite-based
// sign-up, and the existing-account conflict that used to crash with a 500.

if (getenv('PRIVACY_PARITY_TEST') !== '1') {
    fwrite(STDOUT, "Skipping Google sign-in test: set PRIVACY_PARITY_TEST=1\n");
    exit(0);
}

$dsn = (string) getenv('DB_DSN');
if (!preg_match('/^mysql:.*dbname=([^;]+)/', $dsn, $match) || !str_ends_with($match[1], '_privacy_parity_test')) {
    fwrite(STDERR, "DB_DSN must point to the dedicated *_privacy_parity_test database\n");
    exit(2);
}

require __DIR__ . '/../src/bootstrap.php';

use App\Auth\AuthIdentityRepository;
use App\Auth\AuthMethodService;
use App\Auth\AuthService;
use App\Auth\GoogleTokenVerifier;
use App\Auth\InvitationAcceptance;
use App\Auth\InvitationRepository;
use App\Auth\PasswordCredentialRepository;
use App\Auth\SessionIssuer;
use App\Controllers\InvitationController;
use App\Controllers\SessionController;
use App\Core\Config;
use App\Http\HttpException;
use App\Http\Request;
use App\Mail\Mailer;
use App\Monitoring\StructuredLogger;
use App\Security\AuditLogger;
use App\Support\Str;

// Test-only Google signing key, served to the verifier through its certificate cache.
$tmp = sys_get_temp_dir() . '/budget-google-signin-' . bin2hex(random_bytes(6));
mkdir($tmp, 0700, true);
$signingKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
$certificate = openssl_csr_sign(openssl_csr_new(['commonName' => 'budget-google-test'], $signingKey, ['digest_alg' => 'sha256']), null, $signingKey, 1, ['digest_alg' => 'sha256']);
openssl_x509_export($certificate, $certificatePem);
file_put_contents($tmp . '/certs.json', json_encode(['fetched_at' => time(), 'expires_at' => time() + 3600, 'certs' => ['test-kid' => $certificatePem]], JSON_UNESCAPED_SLASHES));
putenv('SESSION_WEB_ALLOWED_ORIGINS=http://localhost:3000');
putenv('GOOGLE_CLIENT_IDS=test-client-id.apps.googleusercontent.com');
putenv('GOOGLE_CERTS_CACHE_PATH=' . $tmp . '/certs.json');
putenv('GOOGLE_CERTS_URL=http://127.0.0.1:9/certs');

$pdo = new PDO($dsn, (string) getenv('DB_USER'), (string) getenv('DB_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
$pdo->exec("SET time_zone = '+00:00'");
$config = Config::load(dirname(__DIR__));
$suffix = bin2hex(random_bytes(5));
$userIds = [];

function check(bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); }
function b64url(string $bytes): string { return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '='); }
function googleToken(OpenSSLAsymmetricKey $key, string $subject, string $email, array $claims = []): string
{
    $header = b64url(json_encode(['alg' => 'RS256', 'typ' => 'JWT', 'kid' => 'test-kid']));
    // Test claims override the defaults; a null claim is sent as JSON null (treated as absent).
    $payload = b64url(json_encode($claims + ['iss' => 'https://accounts.google.com', 'aud' => 'test-client-id.apps.googleusercontent.com', 'sub' => $subject, 'email' => $email, 'email_verified' => true, 'iat' => time(), 'exp' => time() + 600]));
    openssl_sign($header . '.' . $payload, $signature, $key, OPENSSL_ALGO_SHA256);
    return $header . '.' . $payload . '.' . b64url($signature);
}
function signIn(SessionController $controller, string $token, string $inviteToken = ''): App\Http\Response
{
    $body = ['google_id_token' => $token, 'client_type' => 'web'] + ($inviteToken !== '' ? ['invite_token' => $inviteToken] : []);
    return $controller->googleSignIn(new Request('POST', '/api/v1/auth/sessions/google', (string) json_encode($body), [], [], [], [], ['User-Agent' => 'google-signin-test', 'Origin' => 'http://localhost:3000', 'Content-Type' => 'application/json']));
}
function fails(callable $fn, int $status, string $code, string $context): void
{
    try { $fn(); } catch (HttpException $e) {
        check($e->status === $status && $e->errorCode === $code, "{$context}: expected {$status} {$code}, got {$e->status} {$e->errorCode}");
        return;
    }
    throw new RuntimeException("{$context}: expected {$status} {$code}, but it succeeded");
}
function createUser(PDO $pdo, string $email, string $role = 'member'): int
{
    $pdo->prepare("INSERT INTO users (email, display_name, email_verified, role, is_active, financial_privacy_state) VALUES (:email, 'Google Test', 1, :role, 1, 'encrypted')")->execute([':email' => $email, ':role' => $role]);
    return (int) $pdo->lastInsertId();
}
function invite(PDO $pdo, int $inviterId, string $email): string
{
    $token = Str::randomHex(24);
    $pdo->prepare("INSERT INTO invitations (invite_id, invite_token_hash, invitee_name, email, role, invited_by_user_id, email_subject, email_body, expires_at) VALUES (:invite_id, :hash, 'Invitee', :email, 'member', :inviter, 'Join', 'Join Budget', DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 DAY))")
        ->execute([':invite_id' => Str::randomId('inv'), ':hash' => Str::hashSha256($token), ':email' => $email, ':inviter' => $inviterId]);
    return $token;
}
function inviteStatus(PDO $pdo, string $token): string
{
    $stmt = $pdo->prepare('SELECT status FROM invitations WHERE invite_token_hash = :hash');
    $stmt->execute([':hash' => Str::hashSha256($token)]);
    return (string) $stmt->fetchColumn();
}
function sessionCount(PDO $pdo, int $userId): int
{
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM user_sessions WHERE user_id = :id');
    $stmt->execute([':id' => $userId]);
    return (int) $stmt->fetchColumn();
}

$auth = new AuthService($pdo, $config);
$verifier = new GoogleTokenVerifier($config);
$audit = new AuditLogger($pdo);
$identities = new AuthIdentityRepository($pdo);
$passwords = new PasswordCredentialRepository($pdo);
$invitations = new InvitationRepository($pdo);
$issuer = new SessionIssuer($pdo, $config);
$acceptance = new InvitationAcceptance($pdo, $invitations, $passwords, $identities, $audit, $issuer);
$controller = new SessionController($pdo, $auth, $verifier, $audit, $identities, $passwords, $acceptance, $issuer);
$inviteController = new InvitationController($pdo, $auth, $verifier, new Mailer($config), $config, $audit, $acceptance, $invitations, $issuer);

try {
    $inviter = createUser($pdo, "google-inviter-{$suffix}@example.test", 'admin'); $userIds[] = $inviter;

    // 1. A linked Google identity signs in.
    $linkedEmail = "google-linked-{$suffix}@example.test";
    $linked = createUser($pdo, $linkedEmail); $userIds[] = $linked;
    $identities->createGoogle($linked, "sub-linked-{$suffix}", $linkedEmail, true);
    $response = signIn($controller, googleToken($signingKey, "sub-linked-{$suffix}", $linkedEmail));
    check($response->status === 200 && str_starts_with($response->headers['Set-Cookie'][0] ?? '', 'sid='), 'linked Google sign-in failed');
    check(json_decode($response->body, true)['user']['id'] === (string) $linked, 'linked sign-in returned the wrong user');

    check(str_starts_with($response->headers['Set-Cookie'][1] ?? '', 'sid_recent=;'), 'ordinary Google sign-in issued recent proof');
    preg_match('/^sid=([^;]+)/', $response->headers['Set-Cookie'][0], $sid);
    $csrf = json_decode($response->body, true)['session']['csrf_token'];
    $headers = ['X-CSRF-Token' => $csrf];
    $signedRequest = static fn(string $path, array $body): Request => new Request(
        'POST', '/api/v1' . $path, json_encode($body, JSON_THROW_ON_ERROR), [], ['sid' => $sid[1]], [], [], $headers
    );
    $getChallenge = static function () use ($controller, $signedRequest): array {
        $options = $controller->googleReauthOptions($signedRequest('/auth/sessions/reauth/google/options', []));
        check(($options->headers['Cache-Control'] ?? '') === 'no-store', 'Google challenge is cacheable');
        return json_decode($options->body, true, 512, JSON_THROW_ON_ERROR);
    };
    $finish = static fn(array $challenge, array $claims): App\Http\Response => $controller->reauthenticate(
        $signedRequest('/auth/sessions/reauth', [
            'method' => 'google',
            'challenge_id' => $challenge['challenge_id'],
            'google_id_token' => googleToken($signingKey, "sub-linked-{$suffix}", $linkedEmail, $claims),
        ])
    );
    // Google's auth_time is the last Google Account sign-in on the device, often weeks old.
    // Recency comes from the fresh, nonce-bound, single-use challenge instead.
    $weeksAgo = time() - 30 * 86400;
    $proofDeadline = static function () use ($pdo, $sid): int {
        $deadline = $pdo->prepare('SELECT TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), recent_auth_expires_at) FROM user_sessions WHERE session_id = ?');
        $deadline->execute([explode('.', $sid[1], 2)[0]]);
        return (int) $deadline->fetchColumn();
    };
    $issuesProof = static fn(App\Http\Response $response): bool => $response->status === 200
        && preg_match('/^sid_recent=[a-f0-9]{64};/', $response->headers['Set-Cookie'][0] ?? '') === 1;
    $longSignedIn = $getChallenge();
    check($issuesProof($finish($longSignedIn, ['nonce' => $longSignedIn['nonce'], 'auth_time' => $weeksAgo])),
        'Google confirmation with an old auth_time did not issue proof');
    check(abs($proofDeadline() - 900) <= 5, 'Google proof deadline was not based on verification time');
    fails(fn() => $finish($longSignedIn, ['nonce' => $longSignedIn['nonce']]), 403, 'GOOGLE_REAUTH_REQUIRED', 'reused Google challenge');
    $noAuthTime = $getChallenge();
    check($issuesProof($finish($noAuthTime, ['nonce' => $noAuthTime['nonce']])), 'Google confirmation without auth_time did not issue proof');

    $challenge = $getChallenge();
    fails(fn() => $finish($challenge, []), 403, 'GOOGLE_REAUTH_REQUIRED', 'Google token without a nonce');
    fails(fn() => $finish($challenge, ['nonce' => str_repeat('0', 64)]), 403, 'GOOGLE_REAUTH_REQUIRED', 'Google token with another nonce');
    $challenge = $getChallenge();
    fails(fn() => $finish($challenge, ['nonce' => $challenge['nonce'], 'iat' => time() - 3600]), 403, 'GOOGLE_REAUTH_REQUIRED', 'Google token issued before the challenge');
    $challenge = $getChallenge();
    fails(fn() => $finish($challenge, ['nonce' => $challenge['nonce'], 'iat' => null]), 403, 'GOOGLE_REAUTH_REQUIRED', 'Google token without iat');
    $challenge = $getChallenge();
    $pdo->prepare('UPDATE google_session_challenges SET expires_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 SECOND) WHERE challenge_id = ?')
        ->execute([$challenge['challenge_id']]);
    fails(fn() => $finish($challenge, ['nonce' => $challenge['nonce']]), 403, 'GOOGLE_REAUTH_REQUIRED', 'expired Google challenge');
    $signInChallenge = $issuer->googleChallenges()->create(null);
    fails(fn() => $finish($signInChallenge, ['nonce' => $signInChallenge['nonce']]), 403, 'GOOGLE_REAUTH_REQUIRED', 'sign-in challenge used for reauthentication');

    // A challenged sign-in is interactive even when Google's auth_time is old, so a
    // Google-only account can finish onboarding without a separate confirmation.
    $googleSignIn = static fn(array $challenge, array $claims): App\Http\Response => $controller->googleSignIn(new Request(
        'POST', '/api/v1/auth/sessions/google', json_encode([
            'google_id_token' => googleToken($signingKey, "sub-linked-{$suffix}", $linkedEmail, $claims),
            'challenge_id' => $challenge['challenge_id'], 'client_type' => 'web',
        ], JSON_THROW_ON_ERROR), [], [], [], [], ['User-Agent' => 'google-signin-test', 'Origin' => 'http://localhost:3000', 'Content-Type' => 'application/json']
    ));
    $challenge = $issuer->googleChallenges()->create(null);
    $interactive = $googleSignIn($challenge, ['nonce' => $challenge['nonce'], 'auth_time' => $weeksAgo]);
    check($interactive->status === 200 && preg_match('/^sid_recent=[a-f0-9]{64};/', $interactive->headers['Set-Cookie'][1] ?? '') === 1,
        'challenged Google sign-in with an old auth_time did not issue proof');
    $challenge = $issuer->googleChallenges()->create(null);
    $ordinary = $googleSignIn($challenge, ['nonce' => $challenge['nonce'], 'iat' => time() - 3600]);
    check($ordinary->status === 200 && str_starts_with($ordinary->headers['Set-Cookie'][1] ?? '', 'sid_recent=;'),
        'Google sign-in with a token older than its challenge issued proof');
    fails(fn() => $googleSignIn($challenge, ['nonce' => $challenge['nonce']]), 403, 'GOOGLE_REAUTH_REQUIRED', 'reused sign-in challenge');

    // 2. An unlinked Google account without an invite is rejected.
    fails(fn() => signIn($controller, googleToken($signingKey, "sub-stranger-{$suffix}", "google-stranger-{$suffix}@example.test")), 401, 'UNAUTHENTICATED', 'unlinked Google account without invite');

    // 3. Regression: an invite for an email that already has an account (here with
    //    Google linked under a different subject) is a conflict, not a crash, and
    //    never signs the unlinked Google account into that account.
    $existingInvite = invite($pdo, $inviter, $linkedEmail);
    $sessionsBefore = sessionCount($pdo, $linked);
    fails(fn() => signIn($controller, googleToken($signingKey, "sub-other-{$suffix}", $linkedEmail), $existingInvite), 409, 'CONFLICT', 'invite for an existing Google account');
    check(sessionCount($pdo, $linked) === $sessionsBefore, 'conflicting invite created a session for the existing account');
    check(inviteStatus($pdo, $existingInvite) === 'pending', 'conflicting invite was marked accepted');
    check($identities->findByProviderSubject('google', "sub-other-{$suffix}") === false, 'unlinked Google subject was linked');

    // 4. Same for an existing password-only account.
    $passwordEmail = "google-password-{$suffix}@example.test";
    $passwordUser = createUser($pdo, $passwordEmail); $userIds[] = $passwordUser;
    $passwordInvite = invite($pdo, $inviter, $passwordEmail);
    fails(fn() => signIn($controller, googleToken($signingKey, "sub-password-{$suffix}", $passwordEmail), $passwordInvite), 409, 'CONFLICT', 'invite for an existing password account');
    check(sessionCount($pdo, $passwordUser) === 0, 'conflicting invite signed in the password account');

    // 5. The Google email must match the invite email.
    $mismatchInvite = invite($pdo, $inviter, "google-invited-{$suffix}@example.test");
    fails(fn() => signIn($controller, googleToken($signingKey, "sub-mismatch-{$suffix}", "google-someone-else-{$suffix}@example.test"), $mismatchInvite), 409, 'CONFLICT', 'invite email mismatch');

    // 6. An invite for a new email creates the account, links Google, accepts the invite, and signs in.
    $newEmail = "google-new-{$suffix}@example.test";
    $newInvite = invite($pdo, $inviter, $newEmail);
    $created = signIn($controller, googleToken($signingKey, "sub-new-{$suffix}", $newEmail), $newInvite);
    $createdBody = json_decode($created->body, true);
    $newUser = (int) $createdBody['user']['id']; $userIds[] = $newUser;
    check($created->status === 201 && $createdBody['user']['email'] === $newEmail, 'invite sign-up did not create the account');
    check(($identities->findByProviderSubject('google', "sub-new-{$suffix}")['user_id'] ?? null) == $newUser, 'invite sign-up did not link Google');
    check(inviteStatus($pdo, $newInvite) === 'accepted' && sessionCount($pdo, $newUser) === 1, 'invite not accepted or no session issued');

    // The dedicated acceptance route uses the same transaction and keeps its profile defaults.
    $acceptGoogle = static fn(string $inviteToken, string $googleToken, array $extra = []): App\Http\Response => $inviteController->acceptGoogle(new Request(
        'POST', '/api/v1/auth/invitations/accept-google', json_encode([
            'invite_token' => $inviteToken,
            'google_id_token' => $googleToken,
        ] + $extra, JSON_THROW_ON_ERROR), [], [], [], [], ['Origin' => 'http://localhost:3000', 'Content-Type' => 'application/json']
    ));
    $email = "google-dedicated-{$suffix}@example.test";
    $dedicatedInvite = invite($pdo, $inviter, $email);
    $subject = "sub-dedicated-{$suffix}";
    $challenge = $issuer->googleChallenges()->create(null);
    $photo = 'https://example.test/avatar.png';
    $accepted = $acceptGoogle($dedicatedInvite, googleToken($signingKey, $subject, $email, [
        'name' => 'Provider Display Name', 'picture' => $photo, 'nonce' => $challenge['nonce'], 'auth_time' => time() - 30 * 86400,
    ]), ['challenge_id' => $challenge['challenge_id']]);
    $acceptedUser = json_decode($accepted->body, true)['user'];
    $dedicatedUser = (int) $acceptedUser['id'];
    $userIds[] = $dedicatedUser;
    check($accepted->status === 201 && $acceptedUser['display_name'] === 'Provider Display Name' && $acceptedUser['avatar_url'] === $photo, 'dedicated invite acceptance lost Google profile fields');
    check(preg_match('/^sid_recent=[a-f0-9]{64};/', $accepted->headers['Set-Cookie'][1] ?? '') === 1, 'dedicated invite acceptance lost recent Google proof');
    check(inviteStatus($pdo, $dedicatedInvite) === 'accepted' && sessionCount($pdo, $dedicatedUser) === 1, 'dedicated invite acceptance did not complete atomically');
    $duplicateInvite = invite($pdo, $inviter, $email);
    fails(fn() => $acceptGoogle($duplicateInvite, googleToken($signingKey, "sub-duplicate-{$suffix}", $email)), 409, 'CONFLICT', 'dedicated invite for an existing account');
    check(inviteStatus($pdo, $duplicateInvite) === 'pending' && sessionCount($pdo, $dedicatedUser) === 1, 'duplicate dedicated invite changed the existing account');

    // One Google account stays linked to its original account even if its provider email changes.
    $changedEmail = "google-changed-{$suffix}@example.test";
    $changedInvite = invite($pdo, $inviter, $changedEmail);
    fails(fn() => $acceptGoogle($changedInvite, googleToken($signingKey, $subject, $changedEmail)), 409, 'CONFLICT', 'dedicated invite with a linked Google account');
    $account = $pdo->prepare('SELECT id FROM users WHERE email = ?');
    $account->execute([$changedEmail]);
    check($account->fetchColumn() === false && inviteStatus($pdo, $changedInvite) === 'pending', 'Google identity conflict left a partial account or accepted invite');

    $methods = new AuthMethodService($pdo, $identities, $passwords, new StructuredLogger($config));
    fails(fn() => $methods->connectGoogle($passwordUser, $subject, $changedEmail, true), 409, 'CONFLICT', 'connecting a Google account linked elsewhere');
    check($identities->findForUserAndProvider($passwordUser, 'google') === false, 'Google identity conflict attached to another account');
    check((int) $identities->findByProviderSubject('google', $subject)['user_id'] === $dedicatedUser, 'Google identity conflict changed the original link');

    $connectSubject = "sub-connect-{$suffix}";
    $sessionRequest = new Request('GET', '/', '', [], [], [], [], []);
    $acting = $issuer->create($passwordUser, 'native', $sessionRequest);
    $linkRequest = new Request('POST', '/api/v1/me/auth-methods/google', json_encode([
        'google_id_token' => googleToken($signingKey, $connectSubject, $changedEmail),
    ], JSON_THROW_ON_ERROR), [], [], [], [], [
        'Authorization' => 'Session ' . $acting['token'],
        'X-Recent-Auth-Token' => $acting['recent_auth']['token'],
    ]);
    $revoked = $pdo->prepare('SELECT revoked_at IS NOT NULL FROM user_sessions WHERE session_id = ?');
    $otherSession = $issuer->create($passwordUser, 'native', $sessionRequest);
    $linkedResponse = App\Core\App::serve($linkRequest);
    check($linkedResponse->status === 200, 'linking Google failed');
    $revoked->execute([$otherSession['session_id']]);
    check((int) $revoked->fetchColumn() === 1, 'a new Google link should revoke other sessions');
    $otherSession = $issuer->create($passwordUser, 'native', $sessionRequest);
    $retryResponse = App\Core\App::serve($linkRequest);
    check($retryResponse->status === 200 && $retryResponse->body === $linkedResponse->body, 'retrying the same Google link changed the response');
    $revoked->execute([$otherSession['session_id']]);
    check((int) $revoked->fetchColumn() === 0, 'retrying the same Google link revoked another session');
    $linkEvents = $pdo->prepare("SELECT COUNT(*) FROM audit_logs WHERE actor_user_id = ? AND action = 'auth_method.connected'");
    $linkEvents->execute([$passwordUser]);
    check((int) $linkEvents->fetchColumn() === 1, 'retrying the same Google link recorded a duplicate audit event');

    // An invitation's final transition must reject an expired or revoked row.
    foreach ([
        'expired' => 'expires_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 SECOND)',
        'revoked' => "status = 'revoked'",
    ] as $state => $change) {
        $email = "google-{$state}-{$suffix}@example.test";
        $token = invite($pdo, $inviter, $email);
        $row = $invitations->findActiveByToken($token);
        $pdo->prepare("UPDATE invitations SET {$change} WHERE id = :id")->execute([':id' => $row['id']]);
        fails(fn() => $invitations->markAccepted((int) $row['id'], $newUser), 404, 'NOT_FOUND', "final transition for {$state} invite");
        fails(fn() => signIn($controller, googleToken($signingKey, "sub-{$state}-{$suffix}", $email), $token), 404, 'NOT_FOUND', "Google sign-up with {$state} invite");
        check($identities->findByProviderSubject('google', "sub-{$state}-{$suffix}") === false, "{$state} invite linked a Google identity");
    }

    // 7. A linked identity on a deactivated account cannot sign in.
    $pdo->prepare('UPDATE users SET is_active = 0 WHERE id = :id')->execute([':id' => $linked]);
    fails(fn() => signIn($controller, googleToken($signingKey, "sub-linked-{$suffix}", $linkedEmail)), 401, 'UNAUTHENTICATED', 'inactive linked account');

    echo "Google sign-in tests passed\n";
} finally {
    $pdo->prepare('DELETE FROM invitations WHERE invited_by_user_id = :id')->execute([':id' => $inviter ?? 0]);
    foreach (array_reverse($userIds) as $id) {
        foreach (['audit_logs' => 'actor_user_id', 'auth_identities' => 'user_id', 'user_sessions' => 'user_id', 'password_credentials' => 'user_id'] as $table => $column) {
            $pdo->prepare("DELETE FROM {$table} WHERE {$column} = :id")->execute([':id' => $id]);
        }
        $pdo->prepare('DELETE FROM users WHERE id = :id')->execute([':id' => $id]);
    }
    @unlink($tmp . '/certs.json');
    @rmdir($tmp);
}
