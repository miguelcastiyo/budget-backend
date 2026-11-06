<?php

declare(strict_types=1);

// Run only against an explicitly provisioned, disposable database.
$dsn = (string) getenv('DB_DSN');
if (getenv('BACKEND_E2E_TEST') !== '1' || !preg_match('/^mysql:.*(?:^|;)dbname=budget_backend_e2e_test(?:;|$)/', $dsn)) {
    fwrite(STDERR, "Set BACKEND_E2E_TEST=1 and DB_DSN to the disposable budget_backend_e2e_test database.\n");
    exit(2);
}
require __DIR__ . '/../src/bootstrap.php';
$pdo = new PDO($dsn, (string) getenv('DB_USER'), (string) getenv('DB_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/budget-http-e2e-' . bin2hex(random_bytes(8));
mkdir($tmp, 0700);
putenv('RATE_LIMIT_STORAGE_PATH=' . $tmp . '/rate-limit');
putenv('APP_ENV=local');
putenv('APP_DEBUG=true');
putenv('SESSION_COOKIE_SECURE=false');
putenv('ERROR_ALERT_WEBHOOK_URL=');
$socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if (!$socket) throw new RuntimeException("Cannot reserve HTTP port: {$error}");
$address = stream_socket_get_name($socket, false);
fclose($socket);
$process = proc_open([PHP_BINARY, '-S', $address, '-t', $root . '/public', $root . '/public/index.php'], [0 => ['pipe', 'r'], 1 => ['file', $tmp . '/server.log', 'a'], 2 => ['file', $tmp . '/server.log', 'a']], $pipes, $root);
if (!is_resource($process)) throw new RuntimeException('Could not start HTTP server');
fclose($pipes[0]);

function check(bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); }
function request(string $method, string $path, ?array $body = null, string $cookie = '', string $csrf = ''): array {
    global $address;
    $headers = ['Content-Type: application/json'];
    if ($cookie !== '') $headers[] = 'Cookie: ' . $cookie;
    if ($csrf !== '') $headers[] = 'X-CSRF-Token: ' . $csrf;
    $ch = curl_init('http://' . $address . '/api/v1' . $path);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 10]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR));
    $response = curl_exec($ch);
    if ($response === false) throw new RuntimeException('HTTP request failed: ' . curl_error($ch));
    $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    $headersText = substr($response, 0, $headerSize);
    $bodyText = substr($response, $headerSize);
    $json = $bodyText === '' ? [] : json_decode($bodyText, true, 512, JSON_THROW_ON_ERROR);
    preg_match('/^Set-Cookie:\s*(sid=[^;]+)/mi', $headersText, $matches);
    return [$status, $json, $matches[1] ?? ''];
}
function expectStatus(array $response, int $status, string $context): void {
    check($response[0] === $status, $context . ': expected HTTP ' . $status . ', got ' . $response[0] . ' ' . json_encode($response[1]));
}
function b64url(string $value): string { return rtrim(strtr(base64_encode($value), '+/', '-_'), '='); }

try {
    $ready = false;
    for ($i = 0; $i < 100; $i++) {
        $connection = @stream_socket_client('tcp://' . $address, $errno, $error, 0.1);
        if ($connection) { fclose($connection); $ready = true; break; }
        usleep(50000);
    }
    check($ready, 'HTTP server did not start');
    $suffix = bin2hex(random_bytes(8));
    $password = 'e2e-password-' . $suffix;
    $users = [];
    foreach (['owner', 'other'] as $name) {
        $email = $name . '-' . $suffix . '@example.test';
        $pdo->prepare("INSERT INTO users (email, display_name, email_verified, role, is_active) VALUES (?, 'E2E User', 1, 'member', 1)")->execute([$email]);
        $id = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO password_credentials (user_id, password_hash) VALUES (?, ?)')->execute([$id, password_hash($password, PASSWORD_DEFAULT)]);
        $users[] = [$id, $email];
    }

    // 1. Actual password login, cookie authentication, CSRF and logout.
    expectStatus(request('POST', '/auth/sessions/password', ['email' => $users[0][1], 'password' => 'wrong']), 401, 'wrong password');
    expectStatus(request('GET', '/me/vault'), 401, 'anonymous access');
    $login = request('POST', '/auth/sessions/password', ['email' => $users[0][1], 'password' => $password]);
    expectStatus($login, 200, 'login');
    $cookie = $login[2]; $csrf = $login[1]['session']['csrf_token'] ?? '';
    check($cookie !== '' && $csrf !== '', 'login did not return session cookie and CSRF token');
    expectStatus(request('POST', '/me/vault', [], $cookie), 403, 'missing CSRF');
    expectStatus(request('POST', '/me/vault', [], $cookie, 'invalid'), 403, 'invalid CSRF');
    echo "HTTP authentication and CSRF passed\n";

    // 2. Vault setup, persistence, idempotent retry and conflicting retry.
    $vaultPayload = ['crypto_profile_version' => 1, 'passphrase_wrap' => ['kdf' => 'PBKDF2', 'kdf_hash' => 'SHA-256', 'iterations' => App\Privacy\VaultCryptoProfile::KDF_ITERATIONS, 'salt' => b64url(str_repeat('s', 32)), 'wrap_algorithm' => 'AES-KW', 'wrapped_vault_key' => b64url(str_repeat('p', 40))], 'recovery_wrap' => ['wrap_algorithm' => 'AES-KW', 'wrapped_vault_key' => b64url(str_repeat('r', 40))]];
    expectStatus(request('GET', '/me/vault', null, $cookie), 404, 'uninitialized vault');
    $vault = request('POST', '/me/vault', $vaultPayload, $cookie, $csrf);
    expectStatus($vault, 201, 'vault setup');
    $vaultId = $vault[1]['vault_id'] ?? '';
    check($vaultId !== '', 'vault ID missing');
    $loaded = request('GET', '/me/vault', null, $cookie);
    expectStatus($loaded, 200, 'vault retrieval');
    check(($loaded[1]['vault_id'] ?? '') === $vaultId, 'vault was not persisted');
    $retry = request('POST', '/me/vault', $vaultPayload, $cookie, $csrf);
    expectStatus($retry, 201, 'vault retry');
    check(($retry[1]['idempotent'] ?? false) === true && $retry[1]['vault_id'] === $vaultId, 'vault retry did not return the same vault');
    $different = $vaultPayload; $different['passphrase_wrap']['salt'] = b64url(str_repeat('x', 32));
    $conflict = request('POST', '/me/vault', $different, $cookie, $csrf);
    expectStatus($conflict, 409, 'conflicting vault');
    check(($conflict[1]['error']['code'] ?? '') === 'VAULT_ALREADY_INITIALIZED', 'unexpected vault conflict');
    echo "HTTP vault initialization passed\n";

    // 3. Encrypted record round trip and isolation from another account.
    $recordId = 'rec_' . bin2hex(random_bytes(12));
    $ciphertext = b64url(random_bytes(48));
    $envelope = ['vault_id' => $vaultId, 'record_id' => $recordId, 'envelope_version' => 1, 'record_revision' => 1, 'iv' => b64url(str_repeat('i', 12)), 'ciphertext' => $ciphertext, 'sync_sequence' => '0', 'deleted' => false];
    $created = request('POST', '/me/encrypted-records', ['envelope' => $envelope, 'idempotency_key' => 'mut_' . bin2hex(random_bytes(12))], $cookie, $csrf);
    expectStatus($created, 201, 'record creation');
    $record = request('GET', '/me/encrypted-records/' . $recordId, null, $cookie);
    expectStatus($record, 200, 'record retrieval');
    check(($record[1]['ciphertext'] ?? '') === $ciphertext, 'ciphertext did not round trip');
    $other = request('POST', '/auth/sessions/password', ['email' => $users[1][1], 'password' => $password]);
    expectStatus($other, 200, 'second user login');
    $otherVault = request('POST', '/me/vault', $vaultPayload, $other[2], $other[1]['session']['csrf_token']);
    expectStatus($otherVault, 201, 'second user vault');
    $isolated = request('GET', '/me/encrypted-records/' . $recordId, null, $other[2]);
    expectStatus($isolated, 404, 'cross-account record access');
    check(($isolated[1]['error']['code'] ?? '') === 'ENCRYPTED_RECORD_NOT_FOUND', 'unexpected isolation response');
    expectStatus(request('DELETE', '/auth/sessions/current', null, $cookie, $csrf), 204, 'logout');
    expectStatus(request('GET', '/me/vault', null, $cookie), 401, 'revoked session');
    echo "HTTP encrypted records and account isolation passed\n";
} finally {
    proc_terminate($process);
    proc_close($process);
    // Only temporary server files are removed; the disposable database belongs to the caller.
    foreach (glob($tmp . '/rate-limit/*') ?: [] as $file) unlink($file);
    if (is_dir($tmp . '/rate-limit')) rmdir($tmp . '/rate-limit');
    if (is_file($tmp . '/server.log')) unlink($tmp . '/server.log');
    rmdir($tmp);
}
