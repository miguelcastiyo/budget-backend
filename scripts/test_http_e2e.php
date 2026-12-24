<?php

declare(strict_types=1);

// Run only against an explicitly provisioned, disposable database.
$dsn = (string) getenv('DB_DSN');
if (getenv('BACKEND_E2E_TEST') !== '1' || !preg_match('/^mysql:.*(?:^|;)dbname=budget_backend_e2e_test(?:;|$)/', $dsn)) {
    fwrite(STDERR, "Set BACKEND_E2E_TEST=1 and DB_DSN to the disposable budget_backend_e2e_test database.\n");
    exit(2);
}
require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/support/SoftwareAuthenticator.php';
if (($argv[1] ?? '') === 'request') {
    $input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
    $body = json_encode($input['payload'], JSON_THROW_ON_ERROR);
    $request = new App\Http\Request($input['method'] ?? 'POST', $input['path'], $body, [], $input['cookies'], [], [], $input['headers']);
    $response = App\Core\App::serve($request);
    echo json_encode([$response->status, json_decode($response->body, true, flags: JSON_THROW_ON_ERROR)], JSON_THROW_ON_ERROR);
    exit;
}
if (($argv[1] ?? '') === 'confirm-reset') {
    $body = stream_get_contents(STDIN);
    $request = new App\Http\Request('POST', '/api/v1/auth/password-reset/confirm', $body, [], [], [], [], []);
    $response = App\Core\App::serve($request);
    if ($response->status === 200 && (json_decode($response->body, true)['status'] ?? null) !== 'completed') {
        throw new RuntimeException('Unexpected reset confirmation body');
    }
    echo $response->status;
    exit;
}

$pdo = new PDO($dsn, (string) getenv('DB_USER'), (string) getenv('DB_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec("SET time_zone = '+00:00'");
$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/budget-http-e2e-' . bin2hex(random_bytes(8));
mkdir($tmp, 0700);
putenv('RATE_LIMIT_STORAGE_PATH=' . $tmp . '/rate-limit');
putenv('APP_ENV=local');
putenv('APP_DEBUG=true');
putenv('SESSION_COOKIE_SECURE=false');
putenv('SESSION_HARDENING_ENFORCED=1');
putenv('SESSION_WEB_ALLOWED_ORIGINS=http://localhost:3000');
putenv('ERROR_ALERT_WEBHOOK_URL=');
putenv('MAIL_TRANSPORT=log');
putenv('MAIL_LOG_PATH=' . $tmp . '/mail.log');
putenv('PASSWORD_RESET_DELIVERY_KEY=' . bin2hex(random_bytes(32)));
putenv('RATE_LIMIT_PASSWORD_RESET_REQUEST_MAX=6');
putenv('WEBAUTHN_RP_ID=localhost');
putenv('WEBAUTHN_ALLOWED_ORIGINS=http://localhost:3000');
putenv('RATE_LIMIT_AUTH_MAX=20');
putenv('RATE_LIMIT_QUICK_UNLOCK_MAX=40');
putenv('RECENT_AUTH_WINDOW_SECONDS=900');
$socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if (!$socket) throw new RuntimeException("Cannot reserve HTTP port: {$error}");
$address = stream_socket_get_name($socket, false);
fclose($socket);
$process = proc_open([PHP_BINARY, '-S', $address, '-t', $root . '/public', $root . '/public/index.php'], [0 => ['pipe', 'r'], 1 => ['file', $tmp . '/server.log', 'a'], 2 => ['file', $tmp . '/server.log', 'a']], $pipes, $root);
if (!is_resource($process)) throw new RuntimeException('Could not start HTTP server');
fclose($pipes[0]);

function check(bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); }
function request(string $method, string $path, ?array $body = null, string $cookie = '', string $csrf = '', bool $includeRecent = true, array $extraHeaders = []): array {
    return rawRequest($method, '/api/v1' . $path, $body, $cookie, $csrf, $includeRecent, $extraHeaders);
}
function rawRequest(string $method, string $fullPath, ?array $body = null, string $cookie = '', string $csrf = '', bool $includeRecent = true, array $extraHeaders = []): array {
    global $address;
    static $recentCookies = [];
    $headers = ['Content-Type: application/json', 'Origin: http://localhost:3000', ...$extraHeaders];
    if ($cookie !== '') {
        $recent = $includeRecent ? ($recentCookies[$cookie] ?? '') : '';
        $headers[] = 'Cookie: ' . $cookie . ($recent === '' ? '' : '; ' . $recent);
    }
    if ($csrf !== '') $headers[] = 'X-CSRF-Token: ' . $csrf;
    $ch = curl_init('http://' . $address . $fullPath);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 10]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR));
    $response = curl_exec($ch);
    if ($response === false) throw new RuntimeException('HTTP request failed: ' . curl_error($ch));
    $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $headersText = substr($response, 0, $headerSize);
    $bodyText = substr($response, $headerSize);
    $json = $bodyText === '' ? [] : json_decode($bodyText, true, 512, JSON_THROW_ON_ERROR);
    preg_match('/^Set-Cookie:\s*(sid=[^;]+)/mi', $headersText, $matches);
    $newCookie = $matches[1] ?? '';
    if (preg_match('/^Set-Cookie:\s*(sid_recent=[^;]*);/mi', $headersText, $recentMatch) === 1) {
        $recentCookies[$newCookie !== '' ? $newCookie : $cookie] = $recentMatch[1];
    }
    return [$status, $json, $newCookie, $headersText];
}
function expectStatus(array $response, int $status, string $context): void {
    check($response[0] === $status, $context . ': expected HTTP ' . $status . ', got ' . $response[0] . ' ' . json_encode($response[1]));
}

function writeEncryptedRecordsConcurrently(PDO $pdo, int $userId, array $requests): array {
    $workers = [];
    $pdo->beginTransaction();
    try {
        $gate = $pdo->prepare('SELECT user_id FROM encrypted_record_sync_state WHERE user_id = ? LOCK IN SHARE MODE');
        $gate->execute([$userId]);
        check((int) $gate->fetchColumn() === $userId, 'missing encrypted sync row for concurrent write test');
        foreach ($requests as $input) {
            $worker = proc_open([PHP_BINARY, __FILE__, 'request'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR], $pipes);
            check(is_resource($worker), 'could not start encrypted write worker');
            $workers[] = [$worker, $pipes];
            fwrite($pipes[0], json_encode($input, JSON_THROW_ON_ERROR));
            fclose($pipes[0]);
        }

        // Hold a shared lock until both independent requests reach the sequence row.
        $deadline = microtime(true) + 5;
        do {
            $waiting = array_filter($pdo->query('SHOW FULL PROCESSLIST')->fetchAll(PDO::FETCH_ASSOC), static function (array $row): bool {
                $sql = (string) $row['Info'];
                return $row['db'] === 'budget_backend_e2e_test'
                    && str_contains($sql, 'encrypted_record_sync_state')
                    && (str_contains($sql, 'ON DUPLICATE KEY UPDATE') || str_contains($sql, 'FOR UPDATE'));
            });
            $running = array_filter($workers, static fn(array $worker): bool => proc_get_status($worker[0])['running']);
            if (count($waiting) === count($workers) || count($running) < count($workers)) {
                break;
            }
            usleep(10000);
        } while (microtime(true) < $deadline);
        check(count($waiting) === count($workers) || count($running) < count($workers), 'encrypted writes did not reach the sync lock');
        $pdo->commit();

        return array_map(static fn(array $worker): array =>
            json_decode(stream_get_contents($worker[1][1]), true, flags: JSON_THROW_ON_ERROR), $workers);
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        foreach ($workers as [$worker, $pipes]) {
            fclose($pipes[1]);
            proc_close($worker);
        }
    }
}

/** @return list<int> */
function confirmResetsConcurrently(string $token, array $passwords): array {
    $workers = [];
    try {
        foreach ($passwords as $password) {
            $process = proc_open([PHP_BINARY, __FILE__, 'confirm-reset'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR], $pipes);
            if (!is_resource($process)) throw new RuntimeException('Could not start reset worker');
            $workers[] = [$process, $pipes];
        }
        foreach ($workers as $index => [$process, $pipes]) {
            fwrite($pipes[0], json_encode(['reset_token' => $token, 'password' => $passwords[$index]], JSON_THROW_ON_ERROR));
            fclose($pipes[0]);
        }
        $statuses = [];
        foreach ($workers as [$process, $pipes]) {
            $status = stream_get_contents($pipes[1]);
            check(preg_match('/^\d{3}$/', $status) === 1, 'Reset worker did not return a response status');
            $statuses[] = (int) $status;
        }
        return $statuses;
    } finally {
        foreach ($workers as [$process, $pipes]) {
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) fclose($pipe);
            }
            proc_close($process);
        }
    }
}

function b64url(string $value): string { return rtrim(strtr(base64_encode($value), '+/', '-_'), '='); }
function mailedToken(string $to, string $pattern): string {
    global $tmp;
    $lines = is_file($tmp . '/mail.log') ? file($tmp . '/mail.log', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [];
    foreach (array_reverse($lines ?: []) as $line) {
        $entry = json_decode($line, true);
        if (is_array($entry) && ($entry['to'] ?? '') === $to && preg_match($pattern, (string) ($entry['text'] ?? ''), $m) === 1) return rawurldecode($m[1]);
    }
    throw new RuntimeException('No mailed token found for ' . $to);
}

function runPasswordResetDelivery(int $expectedExit = 0, array $environment = []): array {
    $process = proc_open(
        [PHP_BINARY, __DIR__ . '/send_password_reset_emails.php'],
        [1 => ['pipe', 'w'], 2 => STDERR],
        $pipes,
        null,
        $environment + getenv()
    );
    check(is_resource($process), 'could not start password reset delivery worker');
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    check(proc_close($process) === $expectedExit, 'unexpected password reset worker exit status: ' . $output);
    return json_decode($output, true, flags: JSON_THROW_ON_ERROR);
}

function requestMailInWorker(
    string $path,
    array $payload,
    array $cookies,
    array $headers,
    array $environment,
    ?Closure $whileMailBlocked = null
): array {
    global $tmp;
    $mailFile = null;
    $worker = null;
    try {
        if ($whileMailBlocked !== null) {
            $mailFile = fopen($tmp . '/mail.log', 'a');
            check(is_resource($mailFile) && flock($mailFile, LOCK_EX), 'could not block test mail delivery');
        }
        $path = '/api/v1' . $path;
        $worker = proc_open(
            [PHP_BINARY, __FILE__, 'request'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR],
            $pipes,
            null,
            $environment + getenv()
        );
        check(is_resource($worker), 'could not start mail request worker');
        fwrite($pipes[0], json_encode(compact('path', 'payload', 'cookies', 'headers'), JSON_THROW_ON_ERROR));
        fclose($pipes[0]);
        $whileMailBlocked?->__invoke($worker);
    } finally {
        if (is_resource($mailFile)) {
            flock($mailFile, LOCK_UN);
            fclose($mailFile);
        }
        if (is_resource($worker)) {
            $output = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            proc_close($worker);
        }
    }
    return json_decode($output, true, flags: JSON_THROW_ON_ERROR);
}

function assertAccountUnlockedDuringMail(PDO $pdo, int $userId, PDOStatement $committed, array $params, $worker): void {
    $visible = false;
    for ($i = 0; $i < 100 && !$visible; $i++) {
        $committed->execute($params);
        $visible = $committed->fetchColumn() !== false;
        if (!$visible) {
            usleep(50000);
        }
    }
    check($visible && proc_get_status($worker)['running'], 'request must commit while mail delivery is blocked');
    $pdo->beginTransaction();
    try {
        $accountLock = $pdo->prepare('SELECT 1 FROM users WHERE id = ? FOR UPDATE NOWAIT');
        $accountLock->execute([$userId]);
        check((int) $accountLock->fetchColumn() === 1, 'could not lock the account while mail delivery is blocked');
    } finally {
        $pdo->rollBack();
    }
}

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

    // 0. Health probes through the real front controller.
    $live = request('GET', '/health');
    expectStatus($live, 200, 'liveness probe');
    check(($live[1]['check'] ?? '') === 'health' && ($live[1]['ok'] ?? false) === true, 'unexpected liveness body');
    $ready = request('GET', '/ready');
    expectStatus($ready, 200, 'readiness probe');
    check(($ready[1]['dependencies']['database'] ?? '') === 'ok', 'readiness did not report the database as ok');
    echo "HTTP health probes passed\n";

    // 0b. Only /api/v1 exists: unprefixed paths are not routes.
    foreach ([['GET', '/health'], ['GET', '/ready'], ['GET', '/me'], ['POST', '/auth/sessions/password']] as [$method, $path]) {
        $bare = rawRequest($method, $path, $method === 'POST' ? ['email' => 'x@example.test', 'password' => 'x'] : null);
        expectStatus($bare, 404, "unprefixed {$method} {$path}");
        check(($bare[1]['error']['code'] ?? '') === 'NOT_FOUND', "unprefixed {$method} {$path} did not return the NOT_FOUND envelope");
    }
    echo "HTTP unprefixed paths rejected\n";

    // 1. Actual password login, cookie authentication, CSRF and logout.
    expectStatus(request('POST', '/auth/sessions/password', ['email' => $users[0][1], 'password' => 'wrong']), 401, 'wrong password');
    expectStatus(request('GET', '/me/vault'), 401, 'anonymous access');
    $browserDeviceId = 'dev_' . bin2hex(random_bytes(16));
    $loginBody = ['email' => $users[0][1], 'password' => $password];
    $deviceHeaders = ['X-Budget-Device-ID: ' . $browserDeviceId];
    $unsupportedClient = request('POST', '/auth/sessions/password', $loginBody + ['client_type' => ['web']]);
    expectStatus($unsupportedClient, 422, 'reject an invalid session client type');
    check(($unsupportedClient[1]['error']['details'][0]['field'] ?? null) === 'client_type', 'invalid session client type did not return its field error');
    $expectedUserAgent = 'é' . str_repeat('a', 252);
    $userAgentHeaders = ['User-Agent: ' . $expectedUserAgent . 'é'];
    $login = request('POST', '/auth/sessions/password', $loginBody, extraHeaders: [...$deviceHeaders, ...$userAgentHeaders]);
    expectStatus($login, 200, 'login');
    $sessionAgent = $pdo->prepare('SELECT user_agent FROM user_sessions WHERE session_id = ?');
    $sessionAgent->execute([$login[1]['session']['session_id']]);
    check($sessionAgent->fetchColumn() === $expectedUserAgent, 'session user agent was not truncated at a UTF-8 boundary');
    $cookie = $login[2]; $csrf = $login[1]['session']['csrf_token'] ?? '';
    check($cookie !== '' && $csrf !== '', 'login did not return session cookie and CSRF token');
    expectStatus(request('POST', '/me/vault', [], $cookie), 403, 'missing CSRF');
    expectStatus(request('POST', '/me/vault', [], $cookie, 'invalid'), 403, 'invalid CSRF');
    $secondLogin = request('POST', '/auth/sessions/password', $loginBody, extraHeaders: $deviceHeaders);
    expectStatus($secondLogin, 200, 'repeat sign-in on the same device');
    $sameDeviceList = request('GET', '/me/devices', null, $secondLogin[2]);
    expectStatus($sameDeviceList, 200, 'device list after repeat sign-in');
    check(array_column($sameDeviceList[1]['items'] ?? [], 'device_id') === [$browserDeviceId], 'repeat sign-in created a separate device entry');
    echo "HTTP authentication and CSRF passed\n";

    check(($login[1]['user']['user_preferences']['appearance']['accent'] ?? null) === 'sage', 'login did not return the default accent');
    $theme = request('PATCH', '/me/preferences', ['appearance' => ['theme' => 'dark']], $cookie, $csrf);
    expectStatus($theme, 200, 'set initial theme');

    $accent = request('PATCH', '/me/preferences', ['appearance' => ['accent' => 'ocean']], $cookie, $csrf);
    expectStatus($accent, 200, 'save accent');
    check(($accent[1]['appearance']['accent'] ?? null) === 'ocean', 'preference patch did not return the new accent');
    check(($accent[1]['appearance']['theme'] ?? null) === 'dark', 'accent-only patch changed the stored theme');

    $invalidAccent = request('PATCH', '/me/preferences', ['appearance' => ['accent' => 'neon']], $cookie, $csrf);
    expectStatus($invalidAccent, 422, 'reject invalid accent');
    check(($invalidAccent[1]['error']['code'] ?? null) === 'VALIDATION_ERROR', 'invalid accent did not return VALIDATION_ERROR');
    check(($invalidAccent[1]['error']['details'][0] ?? null) === [
        'field' => 'appearance.accent',
        'message' => 'must be one of sage, ocean, teal, plum, ink',
    ], 'invalid accent did not return the expected field error');

    $unknown = request('PATCH', '/me/preferences', ['appearance' => ['unknown' => true]], $cookie, $csrf);
    expectStatus($unknown, 422, 'reject unknown nested preference');
    check(($unknown[1]['error']['details'][0]['field'] ?? '') === 'appearance.unknown', 'nested preference error did not identify the field');
    expectStatus(request('PATCH', '/me/onboarding-state', ['onboarding_dismissed' => true], $cookie, $csrf), 200, 'dismiss onboarding');
    $setupStatus = request('GET', '/me/setup-status', null, $cookie);
    expectStatus($setupStatus, 200, 'setup status after dismissing onboarding');
    check($setupStatus[1] === [
        'budget_profile_complete' => true,
        'has_transactions' => true,
        'has_recurring_expenses' => true,
        'has_imported_data' => true,
        'first_transaction_added' => true,
        'first_recurring_expense_added' => true,
        'first_import_completed' => true,
        'onboarding_dismissed' => true,
        'recommended_next_action' => 'none',
    ], 'setup status returned unexpected account metadata');
    $theme = request('PATCH', '/me/preferences', ['appearance' => ['theme' => 'light']], $cookie, $csrf);
    expectStatus($theme, 200, 'update theme');
    check(($theme[1]['appearance']['accent'] ?? null) === 'ocean', 'theme-only patch changed the stored accent');

    $profile = request('GET', '/me', null, $cookie);
    expectStatus($profile, 200, 'read profile preferences');
    check(($profile[1]['user_preferences']['appearance']['accent'] ?? null) === 'ocean', 'profile did not return the saved accent');
    check(($profile[1]['user_preferences']['onboarding']['dismissed'] ?? null) === true, 'theme patch did not preserve onboarding');
    $badName = request('PATCH', '/me', ['display_name' => ['wrong type']], $cookie, $csrf);
    expectStatus($badName, 422, 'display names must be text');
    expectStatus(request('PATCH', '/me', ['display_name' => str_repeat('é', 121)], $cookie, $csrf), 422, 'display names over the storage limit');
    $renamedProfile = request('PATCH', '/me', ['display_name' => 'Updated E2E User'], $cookie, $csrf, extraHeaders: $userAgentHeaders);
    expectStatus($renamedProfile, 200, 'update display name');
    $auditAgent = $pdo->prepare("SELECT user_agent FROM audit_logs WHERE actor_user_id = ? AND action = 'profile.updated' ORDER BY id DESC LIMIT 1");
    $auditAgent->execute([$users[0][0]]);
    check($auditAgent->fetchColumn() === $expectedUserAgent, 'audit user agent was not truncated at a UTF-8 boundary');
    $savedProfile = request('GET', '/me', null, $cookie);
    expectStatus($savedProfile, 200, 'read the updated profile');
    check($renamedProfile[1] === $savedProfile[1] && $savedProfile[1]['display_name'] === 'Updated E2E User', 'profile update response differs from the saved account');
    echo "HTTP profile preferences passed\n";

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
    $recordId = 'rec_A' . bin2hex(random_bytes(12));
    $ciphertext = b64url(random_bytes(48));
    $envelope = ['vault_id' => $vaultId, 'record_id' => $recordId, 'envelope_version' => 1, 'record_revision' => 1, 'iv' => b64url(str_repeat('i', 12)), 'ciphertext' => $ciphertext, 'sync_sequence' => '0', 'deleted' => false];
    $createKey = 'mut_' . bin2hex(random_bytes(12));
    foreach ([
        ['envelope_version', true, 'ENCRYPTED_RECORD_VERSION_UNSUPPORTED'],
        ['envelope_version', '1extra', 'ENCRYPTED_RECORD_VERSION_UNSUPPORTED'],
        ['record_revision', 1.5, 'ENCRYPTED_RECORD_PAYLOAD_INVALID'],
    ] as [$field, $value, $errorCode]) {
        $invalidRecord = request('POST', '/me/encrypted-records', [
            'envelope' => array_replace($envelope, [$field => $value]),
            'idempotency_key' => $createKey,
        ], $cookie, $csrf);
        expectStatus($invalidRecord, 422, 'invalid encrypted envelope ' . $field);
        check(($invalidRecord[1]['error']['code'] ?? '') === $errorCode, 'unexpected encrypted envelope validation error');
    }
    $created = request('POST', '/me/encrypted-records', ['envelope' => $envelope, 'idempotency_key' => $createKey], $cookie, $csrf);
    expectStatus($created, 201, 'record creation');
    $record = request('GET', '/me/encrypted-records/' . $recordId, null, $cookie);
    expectStatus($record, 200, 'record retrieval');
    check(($record[1]['ciphertext'] ?? '') === $ciphertext, 'ciphertext did not round trip');
    $caseVariant = strtolower($recordId);
    expectStatus(request('GET', '/me/encrypted-records/' . $caseVariant, null, $cookie), 404, 'case-variant record retrieval');
    expectStatus(request('PUT', '/me/encrypted-records/' . $caseVariant, [
        'expected_revision' => 1,
        'envelope' => array_replace($envelope, ['record_id' => $caseVariant, 'record_revision' => 2]),
        'idempotency_key' => 'mut_' . bin2hex(random_bytes(12)),
    ], $cookie, $csrf), 404, 'case-variant record update');

    $legacyId = 'mig:Transaction:' . $suffix;
    $legacyEnvelope = array_replace($envelope, ['record_id' => $legacyId]);
    expectStatus(request('POST', '/me/encrypted-records', [
        'envelope' => $legacyEnvelope,
        'idempotency_key' => 'mut_legacy_create_' . $suffix,
    ], $cookie, $csrf), 201, 'legacy record creation');
    $legacyPath = '/me/encrypted-records/' . rawurlencode($legacyId);
    $legacyRecord = request('GET', $legacyPath, null, $cookie);
    expectStatus($legacyRecord, 200, 'encoded legacy record retrieval');
    check($legacyRecord[1]['record_id'] === $legacyId, 'route encoding changed the legacy record ID');
    expectStatus(request('GET', '/me/encrypted-records/' . $legacyId, null, $cookie), 200, 'literal legacy record retrieval');
    expectStatus(request('GET', '/me/encrypted-records/' . rawurlencode(rawurlencode($legacyId)), null, $cookie), 422, 'double-encoded legacy record ID');
    expectStatus(request('PUT', $legacyPath, [
        'envelope' => array_replace($legacyEnvelope, ['record_revision' => 2]),
        'expected_revision' => 1,
        'idempotency_key' => 'mut_legacy_update_' . $suffix,
    ], $cookie, $csrf), 200, 'encoded legacy record update');
    $legacyDeleted = request('DELETE', $legacyPath, [
        'expected_revision' => 2,
        'idempotency_key' => 'mut_legacy_delete_' . $suffix,
    ], $cookie, $csrf);
    expectStatus($legacyDeleted, 200, 'encoded legacy record deletion');
    check($legacyDeleted[1]['deleted'] === true && $legacyDeleted[1]['record_id'] === $legacyId, 'wrong legacy tombstone');

    $batchEnvelope = array_replace($envelope, ['record_id' => 'rec_' . bin2hex(random_bytes(12))]);
    $batch = [
        'idempotency_key' => 'batch_' . bin2hex(random_bytes(12)),
        'creates' => [['envelope' => $batchEnvelope, 'idempotency_key' => 'mut_' . bin2hex(random_bytes(12))]],
        'updates' => [],
        'tombstones' => [],
    ];
    $batchCreated = request('POST', '/me/encrypted-records/batch', $batch, $cookie, $csrf);
    expectStatus($batchCreated, 200, 'batch creation');
    $batchReplay = request('POST', '/me/encrypted-records/batch', $batch, $cookie, $csrf);
    expectStatus($batchReplay, 200, 'batch replay');
    check($batchReplay[1] === array_replace($batchCreated[1], ['idempotent' => true]), 'batch replay did not return the original result');
    $batchConflict = request('POST', '/me/encrypted-records/batch', array_replace($batch, ['creates' => []]), $cookie, $csrf);
    expectStatus($batchConflict, 409, 'batch key reused with a different payload');
    check(($batchConflict[1]['error']['code'] ?? '') === 'ENCRYPTED_BATCH_IDEMPOTENCY_CONFLICT', 'unexpected batch key conflict code');

    $caseBatch = array_replace($batch, ['idempotency_key' => strtoupper($batch['idempotency_key']), 'creates' => []]);
    expectStatus(request('POST', '/me/encrypted-records/batch', $caseBatch, $cookie, $csrf), 200, 'batch key differing only by case');
    check(request('POST', '/me/encrypted-records/batch', $caseBatch, $cookie, $csrf)[1]['idempotent'] === true, 'case-sensitive batch key did not replay');
    foreach (['creates', 'updates', 'tombstones'] as $field) {
        $invalidBatch = array_replace($caseBatch, [
            'idempotency_key' => 'batch_object_' . $field . '_' . $suffix,
            $field => $field === 'creates' ? (object) $batch['creates'] : new stdClass(),
        ]);
        $invalidList = request('POST', '/me/encrypted-records/batch', $invalidBatch, $cookie, $csrf);
        expectStatus($invalidList, 422, 'JSON object used as a batch list');
        check(($invalidList[1]['error']['code'] ?? '') === 'ENCRYPTED_RECORD_PAYLOAD_INVALID', 'wrong error for a non-list batch field');
    }

    $singleUpdate = [
        'envelope' => array_replace($envelope, ['record_revision' => 2]),
        'expected_revision' => 1,
        'idempotency_key' => 'mut_race_single_' . $suffix,
    ];
    $batchUpdate = [
        'idempotency_key' => 'batch_race_' . $suffix,
        'creates' => [],
        'updates' => [[
            'envelope' => array_replace($batchEnvelope, ['record_revision' => 2]),
            'expected_revision' => 1,
            'idempotency_key' => 'mut_race_batch_' . $suffix,
        ]],
        'tombstones' => [],
    ];
    $session = ['cookies' => ['sid' => substr($cookie, strlen('sid='))], 'headers' => ['X-CSRF-Token' => $csrf]];
    [$singleResult, $batchResult] = writeEncryptedRecordsConcurrently($pdo, $users[0][0], [
        ['method' => 'PUT', 'path' => '/api/v1/me/encrypted-records/' . $recordId, 'payload' => $singleUpdate] + $session,
        ['method' => 'POST', 'path' => '/api/v1/me/encrypted-records/batch', 'payload' => $batchUpdate] + $session,
    ]);
    expectStatus($singleResult, 200, 'concurrent encrypted single update');
    expectStatus($batchResult, 200, 'concurrent encrypted batch update');
    $lastSequence = (int) $batchCreated[1]['records'][0]['sync_sequence'];
    $sync = request('GET', '/me/encrypted-records/sync?after=' . $lastSequence, null, $cookie);
    expectStatus($sync, 200, 'sync after concurrent encrypted updates');
    $changes = $sync[1]['changes'];
    check(array_column($changes, 'sync_sequence') === [(string) ($lastSequence + 1), (string) ($lastSequence + 2)], 'concurrent writes must have consecutive sync sequences');
    check(array_column($changes, 'record_revision', 'record_id') == [$recordId => 2, $batchEnvelope['record_id'] => 2], 'sync did not return both concurrent updates');

    $other = request('POST', '/auth/sessions/password', ['email' => $users[1][1], 'password' => $password]);
    expectStatus($other, 200, 'second user login');
    $otherVault = request('POST', '/me/vault', $vaultPayload, $other[2], $other[1]['session']['csrf_token']);
    expectStatus($otherVault, 201, 'second user vault');
    $isolated = request('GET', '/me/encrypted-records/' . $recordId, null, $other[2]);
    expectStatus($isolated, 404, 'cross-account record access');
    check(($isolated[1]['error']['code'] ?? '') === 'ENCRYPTED_RECORD_NOT_FOUND', 'unexpected isolation response');
    $quickBase = '/me/vault/quick-unlock';
    expectStatus(request('POST', '/auth/sessions/reauth', ['method' => 'password', 'password' => $password], $cookie, $csrf), 200, 'reauthenticate for Quick Unlock registration');
    $quickAuthenticator = new SoftwareAuthenticator();
    $prfInput = b64url(random_bytes(32));
    $invalidWrapper = b64url(random_bytes(41));
    $quickOptions = request('POST', $quickBase . '/registration/options', ['prf_input' => $prfInput], $cookie, $csrf);
    expectStatus($quickOptions, 200, 'Quick Unlock registration options for invalid wrapper');
    $invalidRegistration = request('POST', $quickBase . '/registration/complete', [
        'challenge_id' => $quickOptions[1]['challenge_id'],
        'credential' => $quickAuthenticator->register($quickOptions[1]),
        'prf_input' => $prfInput,
        'wrapped_vault_key' => $invalidWrapper,
    ], $cookie, $csrf);
    expectStatus($invalidRegistration, 422, 'reject an invalid Quick Unlock registration wrapper');
    check(($invalidRegistration[1]['error']['code'] ?? null) === 'VALIDATION_ERROR', 'invalid registration wrapper was not rejected by validation');
    $quickOptions = request('POST', $quickBase . '/registration/options', ['prf_input' => $prfInput], $cookie, $csrf);
    expectStatus($quickOptions, 200, 'Quick Unlock registration options');
    $quickRegistration = request('POST', $quickBase . '/registration/complete', [
        'challenge_id' => $quickOptions[1]['challenge_id'],
        'credential' => $quickAuthenticator->register($quickOptions[1]),
    ], $cookie, $csrf);
    expectStatus($quickRegistration, 201, 'Quick Unlock registration');
    $quickId = $quickRegistration[1]['quick_unlock_id'];
    check($quickRegistration[1]['status'] === 'pending', 'Quick Unlock registration should be pending');
    $quickStatus = request('GET', $quickBase, null, $cookie);
    expectStatus($quickStatus, 200, 'pending Quick Unlock status');
    check($quickStatus[1]['status'] === 'not_enrolled' && $quickStatus[1]['quick_unlock_id'] === null, 'pending Quick Unlock was reported as enrolled');

    $quickOptions = request('POST', $quickBase . '/assertion/options', [], $cookie, $csrf);
    expectStatus($quickOptions, 200, 'Quick Unlock activation options for invalid wrapper');
    $invalidActivation = request('POST', $quickBase . '/assertion/complete', [
        'challenge_id' => $quickOptions[1]['challenge_id'],
        'credential' => $quickAuthenticator->assert($quickOptions[1]),
        'wrapped_vault_key' => $invalidWrapper,
    ], $cookie, $csrf);
    expectStatus($invalidActivation, 422, 'reject an invalid Quick Unlock activation wrapper');
    check(($invalidActivation[1]['error']['code'] ?? null) === 'VALIDATION_ERROR', 'invalid activation wrapper was not rejected by validation');
    $quickStatus = request('GET', $quickBase, null, $cookie);
    expectStatus($quickStatus, 200, 'Quick Unlock status after rejected activation');
    check($quickStatus[1]['status'] === 'not_enrolled', 'rejected activation enabled Quick Unlock');

    $wrapped = b64url(random_bytes(40));
    $quickOptions = request('POST', $quickBase . '/assertion/options', [], $cookie, $csrf);
    expectStatus($quickOptions, 200, 'pending Quick Unlock assertion options');
    $activated = request('POST', $quickBase . '/assertion/complete', [
        'challenge_id' => $quickOptions[1]['challenge_id'],
        'credential' => $quickAuthenticator->assert($quickOptions[1]),
        'wrapped_vault_key' => $wrapped,
    ], $cookie, $csrf);
    expectStatus($activated, 200, 'activate Quick Unlock');
    check($activated[1]['wrapped_vault_key'] === $wrapped && $activated[1]['prf_input'] === $prfInput, 'Quick Unlock activation returned the wrong wrapper');
    $quickStatus = request('GET', $quickBase, null, $cookie);
    expectStatus($quickStatus, 200, 'active Quick Unlock status');
    check($quickStatus[1]['status'] === 'enrolled' && $quickStatus[1]['quick_unlock_id'] === $quickId, 'activated Quick Unlock credential was not reported');

    $wrongInputAuthenticator = new SoftwareAuthenticator();
    $quickOptions = request('POST', $quickBase . '/registration/options', ['prf_input' => $prfInput], $cookie, $csrf);
    expectStatus($quickOptions, 200, 'Quick Unlock replacement options for mismatched PRF input');
    $wrongInput = request('POST', $quickBase . '/registration/complete', [
        'challenge_id' => $quickOptions[1]['challenge_id'],
        'credential' => $wrongInputAuthenticator->register($quickOptions[1]),
        'prf_input' => b64url(random_bytes(32)),
        'wrapped_vault_key' => $wrapped,
    ], $cookie, $csrf);
    expectStatus($wrongInput, 422, 'reject replacement with mismatched PRF input');
    check(($wrongInput[1]['error']['code'] ?? null) === 'VALIDATION_ERROR', 'mismatched PRF input was not rejected by validation');
    $quickStatus = request('GET', $quickBase, null, $cookie);
    expectStatus($quickStatus, 200, 'Quick Unlock status after mismatched replacement');
    check($quickStatus[1]['quick_unlock_id'] === $quickId, 'mismatched PRF input retired the working credential');

    // A challenge issued to a valid session still requires a live session at completion.
    $secondCookie = $secondLogin[2];
    $secondCsrf = $secondLogin[1]['session']['csrf_token'];
    $quickOptions = request('POST', $quickBase . '/assertion/options', [], $secondCookie, $secondCsrf);
    expectStatus($quickOptions, 200, 'Quick Unlock assertion options for another session on the device');
    $quickPayload = [
        'challenge_id' => $quickOptions[1]['challenge_id'],
        'credential' => $quickAuthenticator->assert($quickOptions[1]),
    ];
    $config = \App\Core\Config::load($root);
    $quickRequest = new \App\Http\Request(
        'POST', '/api/v1' . $quickBase . '/assertion/complete', json_encode($quickPayload, JSON_THROW_ON_ERROR),
        [], ['sid' => substr($secondCookie, strlen('sid='))], [], [], ['X-CSRF-Token' => $secondCsrf]
    );
    $quickConnection = \App\Database\Connection::make($config);
    $inFlightAuth = (new \App\Auth\AuthService($quickConnection, $config))->requireAuth($quickRequest, touch: false);
    expectStatus(request('DELETE', '/auth/sessions/current', null, $secondCookie, $secondCsrf), 204, 'revoke Quick Unlock session before completion');
    $quickService = new \App\Privacy\QuickUnlockService(
        $quickConnection, $config, new \App\Privacy\FinancialPrivacyStateService($quickConnection),
        new \App\Privacy\VaultRepository($quickConnection), new \App\Privacy\RecentAuthGuard($config),
        new \App\Privacy\QuickUnlockRepository($quickConnection), new \App\Security\AuditLogger($quickConnection)
    );
    try {
        $quickService->assertionComplete($inFlightAuth, $quickPayload);
        throw new RuntimeException('Quick Unlock completion did not recheck the acting session');
    } catch (\App\Http\HttpException $error) {
        check($error->status === 401, 'Quick Unlock completion did not reject the revoked session');
    }

    $quickOptions = request('POST', $quickBase . '/assertion/options', [], $cookie, $csrf);
    expectStatus($quickOptions, 200, 'active Quick Unlock assertion options');
    $completed = request('POST', $quickBase . '/assertion/complete', [
        'challenge_id' => $quickOptions[1]['challenge_id'],
        'credential' => $quickAuthenticator->assert($quickOptions[1]),
    ], $cookie, $csrf);
    expectStatus($completed, 200, 'complete active Quick Unlock assertion from the live session');
    check($completed[1]['wrapped_vault_key'] === $wrapped, 'active Quick Unlock assertion returned the wrong wrapper');
    $credentialStates = $pdo->prepare('SELECT quick_unlock_id, status FROM vault_quick_unlock_credentials WHERE user_id = ? AND device_id = ? ORDER BY id');
    $retiredQuickIds = [];
    $activeQuickId = $quickId;
    foreach (['pending', 'active'] as $registrationStatus) {
        $previousCredentialId = b64url($quickAuthenticator->credentialId);
        $previousPrfInput = $prfInput;
        $quickAuthenticator = new SoftwareAuthenticator();
        $prfInput = b64url(random_bytes(32));
        $quickOptions = request('POST', $quickBase . '/registration/options', ['prf_input' => $prfInput], $cookie, $csrf);
        expectStatus($quickOptions, 200, 'Quick Unlock replacement registration options');
        $registrationPayload = [
            'challenge_id' => $quickOptions[1]['challenge_id'],
            'credential' => $quickAuthenticator->register($quickOptions[1]),
            'prf_input' => $prfInput,
        ];
        if ($registrationStatus === 'active') {
            $registrationPayload['wrapped_vault_key'] = $wrapped;
        }
        $replacement = request('POST', $quickBase . '/registration/complete', $registrationPayload, $cookie, $csrf);
        expectStatus($replacement, 201, 'register Quick Unlock replacement');
        $replacementId = $replacement[1]['quick_unlock_id'];
        check($replacement[1]['status'] === $registrationStatus, 'unexpected replacement registration status');

        if ($registrationStatus === 'pending') {
            $credentialStates->execute([$users[0][0], $browserDeviceId]);
            check($credentialStates->fetchAll(PDO::FETCH_KEY_PAIR) === [$activeQuickId => 'active', $replacementId => 'pending'], 'pending replacement retired the active credential early');
            $quickOptions = request('POST', $quickBase . '/assertion/options', [], $cookie, $csrf);
            expectStatus($quickOptions, 200, 'pending replacement assertion options');
            $expectedPrfInputs = [
                $previousCredentialId => ['first' => $previousPrfInput],
                b64url($quickAuthenticator->credentialId) => ['first' => $prfInput],
            ];
            $allowedIds = array_column($quickOptions[1]['allowCredentials'] ?? [], 'id');
            $expectedIds = array_keys($expectedPrfInputs);
            sort($allowedIds);
            sort($expectedIds);
            check($allowedIds === $expectedIds, 'Quick Unlock options must allow both the active and pending credential');
            $prfInputs = $quickOptions[1]['extensions']['prf']['evalByCredential'] ?? [];
            ksort($prfInputs);
            ksort($expectedPrfInputs);
            check(
                $prfInputs === $expectedPrfInputs,
                'Quick Unlock options must pair each allowed credential ID with its own stored PRF input'
            );
            expectStatus(request('POST', $quickBase . '/assertion/complete', [
                'challenge_id' => $quickOptions[1]['challenge_id'],
                'credential' => $quickAuthenticator->assert($quickOptions[1]),
                'wrapped_vault_key' => $wrapped,
            ], $cookie, $csrf), 200, 'activate Quick Unlock replacement');
        }

        $retiredQuickIds[$activeQuickId] = 'revoked';
        $activeQuickId = $replacementId;
        $credentialStates->execute([$users[0][0], $browserDeviceId]);
        check($credentialStates->fetchAll(PDO::FETCH_KEY_PAIR) === $retiredQuickIds + [$activeQuickId => 'active'], 'active replacement left other device enrollments authorized');
    }
    $quickOptions = request('POST', $quickBase . '/assertion/options', [], $cookie, $csrf);
    expectStatus($quickOptions, 200, 'Quick Unlock options before device-wide disable');
    // Existing installations can already have multiple active and pending rows on a device.
    $legacyQuick = $pdo->prepare(
        'INSERT INTO vault_quick_unlock_credentials
         (quick_unlock_id, user_id, device_id, credential_id, credential_record, prf_input, wrapped_vault_key, status)
         VALUES (?, ?, ?, ?, JSON_OBJECT(), ?, ?, ?)'
    );
    $legacyActive = 'quick_' . bin2hex(random_bytes(10));
    $legacyPending = 'quick_' . bin2hex(random_bytes(10));
    $otherDeviceQuick = 'quick_' . bin2hex(random_bytes(10));
    $otherAccountQuick = 'quick_' . bin2hex(random_bytes(10));
    $otherDeviceId = 'dev_' . bin2hex(random_bytes(16));
    foreach ([
        [$legacyActive, $users[0][0], $browserDeviceId, 'active'],
        [$legacyPending, $users[0][0], $browserDeviceId, 'pending'],
        [$otherDeviceQuick, $users[0][0], $otherDeviceId, 'active'],
        [$otherAccountQuick, $users[1][0], $browserDeviceId, 'active'],
    ] as [$id, $userId, $deviceId, $status]) {
        $legacyQuick->execute([$id, $userId, $deviceId, random_bytes(32), random_bytes(32), random_bytes(40), $status]);
    }
    expectStatus(request('DELETE', $quickBase, null, $cookie), 403, 'Quick Unlock disable without CSRF');
    $withoutProof = request('DELETE', $quickBase, null, $cookie, $csrf, false);
    expectStatus($withoutProof, 403, 'Quick Unlock disable without recent proof');
    check(($withoutProof[1]['error']['code'] ?? '') === 'RECENT_AUTH_REQUIRED', 'Quick Unlock disable must require recent authentication');
    expectStatus(request('DELETE', $quickBase, null, $cookie, $csrf), 204, 'disable all Quick Unlock credentials on the current device');
    expectStatus(request('DELETE', $quickBase, null, $cookie, $csrf), 204, 'retry Quick Unlock disable');
    $credentialStates->execute([$users[0][0], $browserDeviceId]);
    check($credentialStates->fetchAll(PDO::FETCH_KEY_PAIR) === $retiredQuickIds + [
        $activeQuickId => 'revoked', $legacyActive => 'revoked', $legacyPending => 'revoked',
    ], 'disable left a credential on the current device authorized');
    $credentialStates->execute([$users[0][0], $otherDeviceId]);
    check($credentialStates->fetchAll(PDO::FETCH_KEY_PAIR) === [$otherDeviceQuick => 'active'], 'disable touched another device');
    $credentialStates->execute([$users[1][0], $browserDeviceId]);
    check($credentialStates->fetchAll(PDO::FETCH_KEY_PAIR) === [$otherAccountQuick => 'active'], 'disable touched another account');
    $quickStatus = request('GET', $quickBase, null, $cookie);
    expectStatus($quickStatus, 200, 'Quick Unlock status after disable');
    check($quickStatus[1]['status'] === 'not_enrolled' && $quickStatus[1]['quick_unlock_id'] === null, 'disabled device was still enrolled');
    $revokedAssertion = request('POST', $quickBase . '/assertion/complete', [
        'challenge_id' => $quickOptions[1]['challenge_id'],
        'credential' => $quickAuthenticator->assert($quickOptions[1]),
    ], $cookie, $csrf);
    expectStatus($revokedAssertion, 403, 'refuse Quick Unlock after credential revocation');
    check(($revokedAssertion[1]['error']['code'] ?? '') === 'QUICK_UNLOCK_DEVICE_MISMATCH', 'wrong error for revoked Quick Unlock credential');
    echo "HTTP Quick Unlock assertion lifecycle passed\n";
    // 3b. Vault unlock grace over HTTP: create, redeem, activity, lock; key-bearing responses are not cacheable.
    expectStatus(request('POST', '/me/vault/unlock-grace', [], $cookie), 403, 'unlock grace without CSRF');
    $grace = request('POST', '/me/vault/unlock-grace', [], $cookie, $csrf);
    expectStatus($grace, 201, 'unlock grace create');
    $graceId = $grace[1]['grace_id'] ?? '';
    check(strlen((string) ($grace[1]['grace_key'] ?? '')) === 43 && ($grace[1]['idle_timeout_seconds'] ?? 0) === 600, 'unexpected unlock grace body');
    check(preg_match('/^Cache-Control:\s*no-store/mi', $grace[3]) === 1, 'unlock grace create response is cacheable');
    $redeemed = request('POST', '/me/vault/unlock-grace/' . $graceId . '/redeem', [], $cookie, $csrf);
    expectStatus($redeemed, 200, 'unlock grace redeem');
    check(($redeemed[1]['grace_key'] ?? '') === $grace[1]['grace_key'], 'redeem returned a different key');
    check(preg_match('/^Cache-Control:\s*no-store/mi', $redeemed[3]) === 1, 'unlock grace redeem response is cacheable');
    expectStatus(request('POST', '/me/vault/unlock-grace/' . $graceId . '/activity', [], $cookie, $csrf), 204, 'unlock grace activity');
    $otherRedeem = request('POST', '/me/vault/unlock-grace/' . $graceId . '/redeem', [], $other[2], $other[1]['session']['csrf_token']);
    expectStatus($otherRedeem, 404, 'unlock grace redeemed by another account');
    check(($otherRedeem[1]['error']['code'] ?? '') === 'UNLOCK_GRACE_UNAVAILABLE', 'unexpected cross-account unlock grace error');
    expectStatus(request('DELETE', '/me/vault/unlock-grace', null, $cookie, $csrf), 204, 'unlock grace lock now');
    expectStatus(request('POST', '/me/vault/unlock-grace/' . $graceId . '/redeem', [], $cookie, $csrf), 404, 'unlock grace after lock now');
    $graceBeforeLogout = request('POST', '/me/vault/unlock-grace', [], $cookie, $csrf);
    expectStatus($graceBeforeLogout, 201, 'unlock grace before sign-out');
    echo "HTTP vault unlock grace passed\n";

    // Age the session so sign-out also triggers sliding renewal: the clearing cookie must still win.
    $pdo->prepare('UPDATE user_sessions SET last_seen_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR) WHERE session_id = ?')->execute([explode('.', substr($cookie, strlen('sid=')), 2)[0]]);
    $logout = request('DELETE', '/auth/sessions/current', null, $cookie, $csrf);
    expectStatus($logout, 204, 'logout');
    check(preg_match('/^Set-Cookie:\s*sid=;[^\r\n]*Max-Age=0/mi', $logout[3]) === 1, 'logout did not clear the session cookie');
    expectStatus(request('GET', '/me/vault', null, $cookie), 401, 'revoked session');
    $orphaned = $pdo->prepare('SELECT COUNT(*) FROM vault_unlock_grace_keys g JOIN user_sessions s ON s.session_id = g.session_id WHERE g.grace_id = ? AND s.revoked_at IS NULL');
    $orphaned->execute([$graceBeforeLogout[1]['grace_id']]);
    check((int) $orphaned->fetchColumn() === 0, 'unlock grace is still redeemable after sign-out');
    echo "HTTP encrypted records and account isolation passed\n";

    // 4. Invitation lifecycle: create, preview, accept with password, list, revoke.
    $ownerEmail = 'inviter-' . $suffix . '@example.test';
    $pdo->prepare("INSERT INTO users (email, display_name, email_verified, role, is_active) VALUES (?, 'E2E Owner', 1, 'owner', 1)")->execute([$ownerEmail]);
    $ownerId = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO password_credentials (user_id, password_hash) VALUES (?, ?)')->execute([$ownerId, password_hash($password, PASSWORD_DEFAULT)]);
    $owner = request('POST', '/auth/sessions/password', ['email' => $ownerEmail, 'password' => $password]);
    expectStatus($owner, 200, 'owner login');
    $ownerCookie = $owner[2]; $ownerCsrf = $owner[1]['session']['csrf_token'] ?? '';
    $invite = static fn (string $email): array => request('POST', '/auth/invitations', [
        'invitee_name' => 'E2E Invitee', 'email' => $email, 'role' => 'member',
        'expires_at' => gmdate('c', time() + 86400), 'email_subject' => 'Join Budget', 'email_body' => 'You are invited.',
    ], $ownerCookie, $ownerCsrf);
    expectStatus(request('POST', '/auth/invitations', ['email' => 'x@example.test'], $ownerCookie, $ownerCsrf), 422, 'invalid invitation');
    $inviteeEmail = 'invitee-' . $suffix . '@example.test';
    $created = $invite($inviteeEmail);
    expectStatus($created, 201, 'invitation creation');
    check(($created[1]['status'] ?? '') === 'pending' && ($created[1]['email'] ?? '') === $inviteeEmail, 'unexpected invitation body');
    $inviteToken = mailedToken($inviteeEmail, '#/invite/([^\s]+)#');
    expectStatus(request('GET', '/auth/invitations/preview?invite_token=nope'), 404, 'unknown invitation preview');
    $preview = request('GET', '/auth/invitations/preview?invite_token=' . rawurlencode($inviteToken));
    expectStatus($preview, 200, 'invitation preview');
    check(($preview[1]['email'] ?? '') === $inviteeEmail && ($preview[1]['invite_id'] ?? '') === ($created[1]['invite_id'] ?? '-'), 'preview does not match invitation');
    $shortPassword = request('POST', '/auth/invitations/accept-password', ['invite_token' => $inviteToken, 'display_name' => 'Invitee', 'password' => 'short']);
    expectStatus($shortPassword, 422, 'invitation short password');
    check(($shortPassword[1]['error']['details'][0]['field'] ?? '') === 'password', 'short password error lacks field detail');
    $inviteePassword = 'invitee-password-' . $suffix;
    $accepted = request('POST', '/auth/invitations/accept-password', ['invite_token' => $inviteToken, 'display_name' => 'Invitee', 'password' => $inviteePassword, 'client_type' => 'web']);
    expectStatus($accepted, 201, 'invitation acceptance');
    check($accepted[2] !== '' && ($accepted[1]['session']['csrf_token'] ?? '') !== '', 'acceptance did not start a session');
    check(($accepted[1]['user']['email'] ?? '') === $inviteeEmail && ($accepted[1]['user']['onboarding_complete'] ?? null) === true, 'unexpected accepted user');
    expectStatus(request('POST', '/auth/invitations/accept-password', ['invite_token' => $inviteToken, 'display_name' => 'Invitee', 'password' => $inviteePassword]), 404, 'invitation reuse');
    $listed = request('GET', '/auth/invitations', null, $ownerCookie);
    expectStatus($listed, 200, 'invitation list');
    $listedInvite = array_values(array_filter($listed[1]['items'] ?? [], static fn (array $item): bool => $item['email'] === $inviteeEmail))[0] ?? [];
    check(($listedInvite['status'] ?? '') === 'accepted' && ($listedInvite['accepted_user_name'] ?? '') === 'Invitee', 'accepted invitation not listed as accepted');
    expectStatus($invite($inviteeEmail), 201, 'create another invitation for the existing account');
    $duplicateToken = mailedToken($inviteeEmail, '#/invite/([^\s]+)#');
    $duplicate = request('POST', '/auth/invitations/accept-password', ['invite_token' => $duplicateToken, 'display_name' => 'Duplicate Invitee', 'password' => $inviteePassword]);
    expectStatus($duplicate, 409, 'invite acceptance for an existing email');
    check(($duplicate[1]['error']['code'] ?? '') === 'CONFLICT' && $duplicate[2] === '', 'duplicate invite acceptance issued a session or returned the wrong error');
    expectStatus(request('GET', '/auth/invitations/preview?invite_token=' . rawurlencode($duplicateToken)), 200, 'duplicate invitation stays pending after the conflict');
    expectStatus(request('GET', '/auth/invitations', null, $accepted[2]), 403, 'member cannot list invitations');
    $revokedEmail = 'revoked-' . $suffix . '@example.test';
    $toRevoke = $invite($revokedEmail);
    expectStatus($toRevoke, 201, 'second invitation');
    $revokedToken = mailedToken($revokedEmail, '#/invite/([^\s]+)#');
    expectStatus(request('DELETE', '/auth/invitations/' . $toRevoke[1]['invite_id'], null, $ownerCookie, $ownerCsrf), 204, 'invitation revoke');
    expectStatus(request('DELETE', '/auth/invitations/' . $toRevoke[1]['invite_id'], null, $ownerCookie, $ownerCsrf), 404, 'repeat revoke');
    expectStatus(request('GET', '/auth/invitations/preview?invite_token=' . rawurlencode($revokedToken)), 404, 'revoked invitation preview');
    expectStatus(request('POST', '/auth/invitations/accept-password', ['invite_token' => $revokedToken, 'display_name' => 'Invitee', 'password' => $inviteePassword]), 404, 'revoked invitation acceptance');
    $revokedAccount = $pdo->prepare('SELECT id FROM users WHERE email = ?');
    $revokedAccount->execute([$revokedEmail]);
    check($revokedAccount->fetchColumn() === false, 'revoked invitation created an account');
    echo "HTTP invitation lifecycle passed\n";

    // 5. Session maintenance: CSRF refresh and reauthentication.
    $inviteeCookie = $accepted[2]; $inviteeCsrf = $accepted[1]['session']['csrf_token'];
    $refreshed = request('GET', '/auth/sessions/current', null, $inviteeCookie);
    expectStatus($refreshed, 200, 'CSRF refresh');
    $newCsrf = $refreshed[1]['csrf_token'] ?? '';
    check($newCsrf === $inviteeCsrf, 'CSRF token changed across reads');
    check(preg_match('/^Cache-Control:\s*no-store/mi', $refreshed[3]) === 1, 'CSRF response is cacheable');
    expectStatus(request('POST', '/auth/sessions/reauth', ['method' => 'password', 'password' => 'wrong-password'], $inviteeCookie, $newCsrf), 401, 'reauth wrong password');
    expectStatus(request('POST', '/auth/sessions/reauth', ['method' => 'google', 'google_id_token' => 'x'], $inviteeCookie, $newCsrf), 422, 'reauth method not on account');
    $reauth = request('POST', '/auth/sessions/reauth', ['method' => 'password', 'password' => $inviteePassword], $inviteeCookie, $newCsrf);
    expectStatus($reauth, 200, 'reauth');
    check(($reauth[1]['status'] ?? '') === 'reauthenticated', 'unexpected reauth body');
    expectStatus(request('GET', '/me', null, $inviteeCookie, '', false), 200, 'ordinary access without recent proof');
    $missingProof = request('POST', '/me/passkeys/registration/options', [], $inviteeCookie, $newCsrf, false);
    expectStatus($missingProof, 403, 'sensitive access requires separate recent proof');
    check(($missingProof[1]['error']['code'] ?? '') === 'RECENT_AUTH_REQUIRED', 'missing recent proof error code');
    // Regression: reauth in the same second as the previous one must not report an invalid session.
    for ($i = 1; $i <= 5; $i++) {
        expectStatus(request('POST', '/auth/sessions/reauth', ['method' => 'password', 'password' => $inviteePassword], $inviteeCookie, $newCsrf), 200, "back-to-back reauth #{$i}");
    }
    expectStatus(request('GET', '/auth/sessions/current'), 401, 'anonymous CSRF refresh');

    // Sliding expiry: once the last-seen interval has passed, an authenticated
    // request extends the session and re-sends the same cookie with a fresh Max-Age.
    $inviteeSessionId = explode('.', substr($inviteeCookie, strlen('sid=')), 2)[0];
    $age = $pdo->prepare('UPDATE user_sessions SET last_seen_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 HOUR), expires_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR) WHERE session_id = ?');
    $age->execute([$inviteeSessionId]);
    $renewed = request('GET', '/me', null, $inviteeCookie);
    expectStatus($renewed, 200, 'request that renews the session');
    check($renewed[2] === $inviteeCookie, 'renewed session did not re-send the same session cookie');
    check(preg_match('/^Set-Cookie:\s*sid=[^\r\n]*;\s*HttpOnly;\s*SameSite=Lax;\s*Max-Age=(\d+)/mi', $renewed[3], $maxAge) === 1 && abs((int) $maxAge[1] - 168 * 3600) <= 5, 'renewed cookie Max-Age is not a full TTL');
    check(preg_match('/^Cache-Control:\s*no-store/mi', $renewed[3]) === 1, 'response that renews the session cookie is cacheable');
    $expiry = $pdo->prepare('SELECT TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), expires_at) FROM user_sessions WHERE session_id = ?');
    $expiry->execute([$inviteeSessionId]);
    check(abs((int) $expiry->fetchColumn() - 168 * 3600) <= 5, 'session expiry was not extended in the database');
    $notRenewed = request('GET', '/me', null, $inviteeCookie);
    check($notRenewed[2] === '', 'session cookie re-sent inside the last-seen interval');
    echo "HTTP session maintenance passed\n";

    // Device status uses the session's expiry and revocation, even on a device with several sessions.
    $expiredDevice = 'dev_expired_' . $suffix;
    $revokedDevice = 'dev_revoked_' . $suffix;
    $mixedDevice = 'dev_mixed_' . $suffix;
    $expiredAt = gmdate('Y-m-d H:i:s', time() - 60);
    $activeUntil = gmdate('Y-m-d H:i:s', time() + 3600);
    $earlierActivity = gmdate('Y-m-d H:i:s', time() - 1800);
    $laterActivity = gmdate('Y-m-d H:i:s', time() - 120);
    $insertDeviceSession = $pdo->prepare(
        "INSERT INTO user_sessions (session_id, user_id, device_id, session_secret_hash, client_type, user_agent, last_seen_at, expires_at, revoked_at)
         VALUES (?, ?, ?, ?, 'web', ?, ?, ?, ?)"
    );
    foreach ([
        [$expiredDevice, 'Safari', $laterActivity, $expiredAt, null],
        [$revokedDevice, 'Safari', $laterActivity, $activeUntil, $expiredAt],
        [$mixedDevice, 'Safari', $earlierActivity, $activeUntil, null],
        [$mixedDevice, 'Chrome', $laterActivity, $expiredAt, null],
    ] as $fixture) {
        [$deviceId, $userAgent, $lastSeenAt, $expiresAt, $revokedAt] = $fixture;
        $insertDeviceSession->execute([
            'ses_device_' . bin2hex(random_bytes(10)), $accepted[1]['user']['id'], $deviceId,
            bin2hex(random_bytes(32)), $userAgent, $lastSeenAt, $expiresAt, $revokedAt,
        ]);
    }
    $devices = request('GET', '/me/devices', null, $inviteeCookie);
    expectStatus($devices, 200, 'device list');
    $byDevice = array_column($devices[1]['items'], null, 'device_id');
    check(($byDevice[$expiredDevice]['status'] ?? null) === 'expired' && $byDevice[$expiredDevice]['revoked_at'] === null, 'expired session has the wrong device status');
    check(($byDevice[$revokedDevice]['status'] ?? null) === 'revoked' && $byDevice[$revokedDevice]['revoked_at'] === $expiredAt, 'revoked session has the wrong device status');
    check(($byDevice[$mixedDevice]['status'] ?? null) === 'active' && $byDevice[$mixedDevice]['expires_at'] === $activeUntil
        && $byDevice[$mixedDevice]['label'] === 'Safari', 'device did not expose the metadata of its live session');
    echo "HTTP device session status passed\n";

    // Quick Unlock is device-scoped and survives retention of the last session.
    $quickDevice = 'dev_quick_' . $suffix;
    $pendingDevice = 'dev_pending_' . $suffix;
    $otherQuickDevice = 'dev_other_quick_' . $suffix;
    $oldSessionId = 'ses_quick_' . $suffix;
    $retentionConfig = \App\Core\Config::load($root);
    $retentionDays = max(1, $retentionConfig->getInt('RETENTION_EXPIRED_DAYS', 30));
    $oldExpiry = gmdate('Y-m-d H:i:s', time() - ($retentionDays + 1) * 86400);
    $inviteeId = $accepted[1]['user']['id'];
    $insertDeviceSession->execute([$oldSessionId, $inviteeId, $quickDevice, bin2hex(random_bytes(32)), 'Safari', $oldExpiry, $oldExpiry, null]);
    $insertQuick = $pdo->prepare(
        'INSERT INTO vault_quick_unlock_credentials
         (quick_unlock_id, user_id, device_id, credential_id, credential_record, prf_input, wrapped_vault_key, status, created_at, last_used_at)
         VALUES (?, ?, ?, ?, JSON_OBJECT(), ?, ?, ?, ?, ?)'
    );
    foreach ([
        [$inviteeId, $quickDevice, 'active', $laterActivity],
        [$inviteeId, $quickDevice, 'pending', null],
        [$inviteeId, $pendingDevice, 'pending', null],
        [$ownerId, $otherQuickDevice, 'active', $laterActivity],
    ] as [$userId, $deviceId, $status, $usedAt]) {
        $insertQuick->execute(['quick_' . bin2hex(random_bytes(10)), $userId, $deviceId, random_bytes(32), random_bytes(32), random_bytes(48), $status, $earlierActivity, $usedAt]);
    }
    $pruner = new \App\Maintenance\RetentionPruner($pdo, $retentionConfig, $tmp . '/rate-limit');
    $pruner->run();
    $sessionExists = $pdo->prepare('SELECT 1 FROM user_sessions WHERE session_id = ?');
    $sessionExists->execute([$oldSessionId]);
    check($sessionExists->fetchColumn() === false, 'retention kept the old session fixture');

    $devices = request('GET', '/me/devices', null, $inviteeCookie);
    expectStatus($devices, 200, 'device list after pruning');
    $byDevice = array_column($devices[1]['items'], null, 'device_id');
    check(($byDevice[$quickDevice] ?? null) === [
        'id' => $quickDevice, 'device_id' => $quickDevice, 'client_type' => null, 'label' => 'Device',
        'created_at' => $earlierActivity, 'last_seen_at' => $laterActivity, 'expires_at' => null, 'revoked_at' => null,
        'is_current' => false, 'status' => 'expired', 'quick_unlock' => ['status' => 'enabled'],
    ], 'device with only Quick Unlock must expose coarse enrollment metadata');
    check(($byDevice[$pendingDevice]['quick_unlock']['status'] ?? null) === 'pending', 'pending enrollment must stay visible');
    check(!isset($byDevice[$otherQuickDevice]), 'another account Quick Unlock device was listed');

    $quickPath = '/me/devices/' . $quickDevice;
    $withoutProof = request('DELETE', $quickPath, null, $inviteeCookie, $newCsrf, false);
    expectStatus($withoutProof, 403, 'Quick Unlock-only device removal without recent proof');
    check(($withoutProof[1]['error']['code'] ?? null) === 'RECENT_AUTH_REQUIRED', 'Quick Unlock-only device removal must require recent proof');
    expectStatus(request('DELETE', '/me/devices/' . $otherQuickDevice, null, $inviteeCookie, $newCsrf), 404, 'Quick Unlock-only device from another account');
    $removed = request('DELETE', $quickPath, null, $inviteeCookie, $newCsrf);
    expectStatus($removed, 200, 'remove Quick Unlock-only device');
    check($removed[1] === ['status' => 'removed', 'device_id' => $quickDevice, 'current_device' => false], 'unexpected removal response');
    expectStatus(request('DELETE', $quickPath, null, $inviteeCookie, $newCsrf), 200, 'retry Quick Unlock-only device removal');
    expectStatus(request('DELETE', '/me/devices/' . $pendingDevice, null, $inviteeCookie, $newCsrf), 200, 'remove pending Quick Unlock-only device');
    $credentialStatuses = $pdo->prepare('SELECT status FROM vault_quick_unlock_credentials WHERE device_id = ? ORDER BY id');
    foreach ([$quickDevice => ['revoked', 'revoked'], $pendingDevice => ['revoked'], $otherQuickDevice => ['active']] as $deviceId => $statuses) {
        $credentialStatuses->execute([$deviceId]);
        check($credentialStatuses->fetchAll(PDO::FETCH_COLUMN) === $statuses, 'unexpected Quick Unlock credential state after removal');
    }
    $devices = request('GET', '/me/devices', null, $inviteeCookie);
    expectStatus($devices, 200, 'device list after Quick Unlock-only removal');
    $byDevice = array_column($devices[1]['items'], null, 'device_id');
    check(!isset($byDevice[$quickDevice]) && !isset($byDevice[$pendingDevice]), 'removed Quick Unlock-only device remained visible');
    echo "HTTP Quick Unlock device retention passed\n";

    // 5b. Passkeys: register on a recently authenticated session, sign in with one
    // assertion (no email or password), re-authenticate, remove.
    $passkey = new SoftwareAuthenticator();
    expectStatus(request('POST', '/me/passkeys/registration/options', [], $inviteeCookie), 403, 'passkey registration without CSRF');
    $registration = request('POST', '/me/passkeys/registration/options', [], $inviteeCookie, $newCsrf);
    expectStatus($registration, 200, 'passkey registration options');
    $registered = request('POST', '/me/passkeys/registration/complete', ['challenge_id' => $registration[1]['challenge_id'], 'credential' => $passkey->register($registration[1]), 'name' => 'iPhone'], $inviteeCookie, $newCsrf);
    expectStatus($registered, 201, 'passkey registration');
    $passkeyId = (string) ($registered[1]['passkey_id'] ?? '');
    $listedPasskeys = request('GET', '/me/passkeys', null, $inviteeCookie);
    expectStatus($listedPasskeys, 200, 'passkey list');
    check(array_column($listedPasskeys[1]['passkeys'] ?? [], 'passkey_id') === [$passkeyId], 'registered passkey not listed');
    $methodsAfterPasskey = request('GET', '/me/auth-methods', null, $inviteeCookie);
    check(array_column($methodsAfterPasskey[1]['methods'] ?? [], 'type') === ['password'], 'passkey listed as an auth method');

    $signInOptions = request('POST', '/auth/passkeys/options', []);
    expectStatus($signInOptions, 200, 'passkey sign-in options');
    check(preg_match('/^Cache-Control:\s*no-store/mi', $signInOptions[3]) === 1, 'passkey sign-in options are cacheable');
    $passkeySignIn = request('POST', '/auth/sessions/passkey', ['challenge_id' => $signInOptions[1]['challenge_id'], 'credential' => $passkey->assert($signInOptions[1])]);
    expectStatus($passkeySignIn, 200, 'passkey sign-in');
    $passkeyCookie = $passkeySignIn[2]; $passkeyCsrf = $passkeySignIn[1]['session']['csrf_token'] ?? '';
    check($passkeyCookie !== '' && $passkeyCookie !== $inviteeCookie && $passkeyCsrf !== '', 'passkey sign-in did not start a new cookie session');
    $passkeyMe = request('GET', '/me', null, $passkeyCookie);
    expectStatus($passkeyMe, 200, '/me on the passkey session');
    check(($passkeyMe[1]['email'] ?? '') === $inviteeEmail, 'passkey session belongs to the wrong user');
    expectStatus(request('POST', '/auth/sessions/passkey', ['challenge_id' => $signInOptions[1]['challenge_id'], 'credential' => $passkey->assert($signInOptions[1])]), 401, 'replayed passkey sign-in');
    $strangerKey = new SoftwareAuthenticator();
    $strangerKey->userHandle = random_bytes(32);
    $strangerOptions = request('POST', '/auth/passkeys/options', []);
    $stranger = request('POST', '/auth/sessions/passkey', ['challenge_id' => $strangerOptions[1]['challenge_id'], 'credential' => $strangerKey->assert($strangerOptions[1])]);
    expectStatus($stranger, 401, 'unregistered passkey sign-in');
    check(($stranger[1]['error']['code'] ?? '') === 'PASSKEY_NOT_RECOGNIZED', 'unregistered passkey error code');

    $reauthOptions = request('POST', '/me/passkeys/reauth/options', [], $passkeyCookie, $passkeyCsrf);
    expectStatus($reauthOptions, 200, 'passkey reauth options');
    $passkeyReauth = request('POST', '/auth/sessions/reauth', ['method' => 'passkey', 'challenge_id' => $reauthOptions[1]['challenge_id'], 'credential' => $passkey->assert($reauthOptions[1])], $passkeyCookie, $passkeyCsrf);
    expectStatus($passkeyReauth, 200, 'passkey reauth');
    expectStatus(request('DELETE', '/me/passkeys/' . $passkeyId, null, $passkeyCookie, $passkeyCsrf), 204, 'passkey removal');
    $afterRemoval = request('POST', '/auth/passkeys/options', []);
    expectStatus(request('POST', '/auth/sessions/passkey', ['challenge_id' => $afterRemoval[1]['challenge_id'], 'credential' => $passkey->assert($afterRemoval[1])]), 401, 'removed passkey sign-in');

    // Passkey sign-in attempts share the per-IP sign-in limit.
    $passkeyLimited = null;
    for ($i = 0; $i < 25 && $passkeyLimited === null; $i++) {
        $attempt = request('POST', '/auth/sessions/passkey', ['challenge_id' => 'pkc_00000000000000000000', 'credential' => []]);
        if ($attempt[0] === 429) $passkeyLimited = $attempt;
    }
    check($passkeyLimited !== null && preg_match('/^Retry-After:\s*\d+/mi', $passkeyLimited[3]) === 1, 'passkey sign-in is not rate limited');
    echo "HTTP passkeys passed\n";

    // Inline compatibility mode releases the account lock even if the mailer stalls.
    $committedReset = $pdo->prepare('SELECT 1 FROM password_reset_requests WHERE user_id = ? AND delivery_after IS NULL');
    $inlineReset = requestMailInWorker(
        '/auth/password-reset/request',
        ['email' => $ownerEmail],
        [],
        [],
        ['PASSWORD_RESET_DELIVERY_KEY' => ''],
        static fn($worker) => assertAccountUnlockedDuringMail($pdo, $ownerId, $committedReset, [$ownerId], $worker)
    );
    expectStatus($inlineReset, 202, 'inline password reset');
    mailedToken($ownerEmail, '#/password-reset/([^\s]+)#');

    // 6. Password reset: request, confirm, old password stops working.
    $expiredJob = $pdo->prepare(
        'UPDATE password_reset_requests SET delivery_after = UTC_TIMESTAMP(), expires_at = UTC_TIMESTAMP() WHERE user_id = ?'
    );
    $expiredJob->execute([$ownerId]);
    check(runPasswordResetDelivery()['skipped'] === 1, 'worker attempted to deliver an expired job');
    $unknownReset = request('POST', '/auth/password-reset/request', ['email' => 'nobody-' . $suffix . '@example.test']);
    expectStatus($unknownReset, 202, 'reset for unknown email');
    $mailBeforeReset = file_get_contents($tmp . '/mail.log');
    expectStatus(request('POST', '/auth/password-reset/request', ['email' => $inviteeEmail]), 202, 'reset request later superseded before delivery');
    $resetRequested = request('POST', '/auth/password-reset/request', ['email' => $inviteeEmail]);
    expectStatus($resetRequested, 202, 'reset request');
    check($resetRequested[1] === $unknownReset[1] && ($resetRequested[1]['status'] ?? '') === 'accepted', 'reset response discloses account existence');
    check(file_get_contents($tmp . '/mail.log') === $mailBeforeReset, 'HTTP request already attempted mail delivery');
    $failedDelivery = runPasswordResetDelivery(1, ['MAIL_LOG_PATH' => $tmp . '/mail.log/invalid']);
    check($failedDelivery['retrying'] === 1 && $failedDelivery['sent'] === 0, 'delivery failure did not leave the latest job queued');
    check(runPasswordResetDelivery()['sent'] === 0, 'delivery retried before its next attempt');
    $makeDue = $pdo->prepare("UPDATE password_reset_requests SET delivery_after = UTC_TIMESTAMP() WHERE user_id = ? AND status = 'pending'");
    $makeDue->execute([$inviteeId]);
    check($makeDue->rowCount() === 1, 'expected one current reset request to retry');
    check(runPasswordResetDelivery()['sent'] === 1, 'worker did not deliver the current reset request');
    check(runPasswordResetDelivery()['sent'] === 0, 'completed delivery ran twice');
    $supersededToken = mailedToken($inviteeEmail, '#/password-reset/([^\s]+)#');
    expectStatus(request('POST', '/auth/password-reset/request', ['email' => $inviteeEmail]), 202, 'replacement reset request');
    check(runPasswordResetDelivery()['sent'] === 1, 'worker did not deliver the replacement reset link');
    $resetToken = mailedToken($inviteeEmail, '#/password-reset/([^\s]+)#');
    check($resetToken !== $supersededToken, 'replacement reset request reused a token');
    expectStatus(request('POST', '/auth/password-reset/confirm', ['reset_token' => $supersededToken, 'password' => 'new-password-123']), 422, 'superseded reset token');
    expectStatus(request('POST', '/auth/password-reset/confirm', ['reset_token' => 'nope', 'password' => 'new-password-123']), 422, 'unknown reset token');
    expectStatus(request('POST', '/auth/password-reset/confirm', ['reset_token' => $resetToken, 'password' => str_repeat('a', 73)]), 422, 'over-length reset password');
    $resetPasswords = ['reset-password-a-' . $suffix, 'reset-password-b-' . $suffix];
    $statuses = confirmResetsConcurrently($resetToken, $resetPasswords);
    check($statuses === [200, 422] || $statuses === [422, 200], 'Concurrent reset confirmations must have one winner');
    $resetPassword = $resetPasswords[array_search(200, $statuses, true)];
    $rejectedPassword = $resetPasswords[array_search(422, $statuses, true)];
    expectStatus(request('POST', '/auth/password-reset/confirm', ['reset_token' => $resetToken, 'password' => $resetPassword]), 422, 'reset token reuse');
    expectStatus(request('GET', '/me', null, $inviteeCookie), 401, 'session issued before password reset');
    expectStatus(request('POST', '/auth/sessions/password', ['email' => $inviteeEmail, 'password' => $inviteePassword]), 401, 'old password after reset');
    expectStatus(request('POST', '/auth/sessions/password', ['email' => $inviteeEmail, 'password' => $rejectedPassword]), 401, 'rejected password after reset');
    $resetLogin = request('POST', '/auth/sessions/password', ['email' => $inviteeEmail, 'password' => $resetPassword]);
    expectStatus($resetLogin, 200, 'new password after reset');
    $resetMail = null;
    foreach (array_reverse(file($tmp . '/mail.log', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) as $line) {
        $entry = json_decode($line, true);
        if (is_array($entry) && ($entry['to'] ?? '') === $inviteeEmail && str_contains((string) ($entry['subject'] ?? ''), 'Reset')) { $resetMail = $entry; break; }
    }
    check(is_array($resetMail) && str_contains((string) $resetMail['html'], 'name="color-scheme"') && str_contains((string) $resetMail['text'], 'This link expires in 30 minutes.'), 'reset email was not rendered with the mobile layout and relative expiry');
    echo "HTTP password reset passed\n";

    // A recovery-email change needs recent authentication at both steps.
    $resetCookie = $resetLogin[2];
    $resetCsrf = $resetLogin[1]['session']['csrf_token'];
    $resetSessionId = $resetLogin[1]['session']['session_id'];
    $ageAuth = $pdo->prepare('UPDATE user_sessions SET recent_auth_expires_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 2 HOUR) WHERE session_id = ?');
    $newEmail = 'updated-' . $suffix . '@example.test';
    $emailChange = ['new_email' => $newEmail];
    $ageAuth->execute([$resetSessionId]);
    $staleRequest = request('POST', '/me/email-change/request', $emailChange, $resetCookie, $resetCsrf);
    expectStatus($staleRequest, 403, 'email change request with stale authentication');
    check(($staleRequest[1]['error']['code'] ?? '') === 'RECENT_AUTH_REQUIRED', 'email change request did not require reauthentication');

    $reauthenticate = ['method' => 'password', 'password' => $resetPassword];
    $emailChangeReauth = request('POST', '/auth/sessions/reauth', $reauthenticate, $resetCookie, $resetCsrf);
    expectStatus($emailChangeReauth, 200, 'reauthenticate to request email change');
    check(preg_match('/^Set-Cookie:\s*sid_recent=([^;]+);/mi', $emailChangeReauth[3], $recentCookie) === 1, 'email change is missing recent-auth proof');
    $emailChangeCookies = ['sid' => substr($resetCookie, strlen('sid=')), 'sid_recent' => $recentCookie[1]];
    $emailChangeHeaders = ['Origin' => 'http://localhost:3000', 'X-CSRF-Token' => $resetCsrf, 'Content-Type' => 'application/json'];
    expectStatus(request('POST', '/auth/password-reset/request', ['email' => $inviteeEmail]), 202, 'issue a reset link to the old email');
    check(runPasswordResetDelivery()['sent'] === 1, 'worker did not deliver the old email reset link');
    $oldEmailReset = mailedToken($inviteeEmail, '#/password-reset/([^\s]+)#');
    $priorEmail = 'pending-' . $suffix . '@example.test';
    $committedChange = $pdo->prepare("SELECT status FROM email_change_requests WHERE user_id = ? AND new_email = ?");
    $priorRequest = requestMailInWorker(
        '/me/email-change/request',
        ['new_email' => $priorEmail],
        $emailChangeCookies,
        $emailChangeHeaders,
        [],
        static fn($worker) => assertAccountUnlockedDuringMail($pdo, (int) $inviteeId, $committedChange, [$inviteeId, $priorEmail], $worker)
    );
    expectStatus($priorRequest, 202, 'first email change request');
    $priorCode = mailedToken($priorEmail, '/^(\d{6})$/m');

    $failedRequest = requestMailInWorker(
        '/me/email-change/request',
        $emailChange,
        $emailChangeCookies,
        $emailChangeHeaders,
        ['MAIL_LOG_PATH' => $tmp . '/mail.log/invalid']
    );
    expectStatus($failedRequest, 500, 'email change when delivery fails');
    check(($failedRequest[1]['error']['message'] ?? '') === 'Could not send the verification email. Try again.', 'email change delivery error must be safe to display');
    $committedChange->execute([$inviteeId, $newEmail]);
    check($committedChange->fetchColumn() === 'cancelled', 'undelivered email change request should be cancelled');
    $committedChange->execute([$inviteeId, $priorEmail]);
    check($committedChange->fetchColumn() === 'verification_pending', 'delivery failure cancelled an earlier email change request');

    $emailRequested = request('POST', '/me/email-change/request', $emailChange, $resetCookie, $resetCsrf);
    expectStatus($emailRequested, 202, 'email change request');
    $verification = [
        'email_change_id' => $emailRequested[1]['email_change_id'],
        'verification_code' => mailedToken($newEmail, '/^(\d{6})$/m'),
    ];

    $ageAuth->execute([$resetSessionId]);
    $staleVerify = request('POST', '/me/email-change/verify', $verification, $resetCookie, $resetCsrf);
    expectStatus($staleVerify, 403, 'email change verification with stale authentication');
    check(($staleVerify[1]['error']['code'] ?? '') === 'RECENT_AUTH_REQUIRED', 'email verification did not require reauthentication');
    expectStatus(request('POST', '/auth/sessions/reauth', $reauthenticate, $resetCookie, $resetCsrf), 200, 'reauthenticate to verify email change');
    $verified = request('POST', '/me/email-change/verify', $verification, $resetCookie, $resetCsrf);
    expectStatus($verified, 200, 'verify email change');
    check($verified[1] === ['email' => $newEmail, 'email_verified' => true], 'email change did not return the verified address');
    expectStatus(request('POST', '/me/email-change/verify', $verification, $resetCookie, $resetCsrf), 404, 'used email change code');
    expectStatus(request('POST', '/me/email-change/verify', [
        'email_change_id' => $priorRequest[1]['email_change_id'], 'verification_code' => $priorCode,
    ], $resetCookie, $resetCsrf), 404, 'other pending email change code');
    expectStatus(request('POST', '/auth/password-reset/confirm', ['reset_token' => $oldEmailReset, 'password' => $rejectedPassword]), 422, 'old email password reset link after the address changes');
    expectStatus(request('POST', '/auth/sessions/password', ['email' => $newEmail, 'password' => $resetPassword]), 200, 'sign-in with the new email');
    $otherAccountSession = request('POST', '/auth/sessions/password', ['email' => $newEmail, 'password' => $resetPassword]);
    expectStatus($otherAccountSession, 200, 'second live session before password change');
    expectStatus(request('POST', '/auth/password-reset/request', ['email' => $newEmail]), 202, 'issue reset link before password change');
    check(runPasswordResetDelivery()['sent'] === 1, 'worker did not deliver the pre-change reset link');
    $preChangeReset = mailedToken($newEmail, '#/password-reset/([^\s]+)#');
    expectStatus(request('PATCH', '/me/auth-methods/password', ['password' => 'account-changed-password'], $resetCookie, $resetCsrf), 200, 'change account password');
    expectStatus(request('GET', '/me', null, $resetCookie), 200, 'current session after password change');
    expectStatus(request('GET', '/me', null, $otherAccountSession[2]), 401, 'other session revoked by password change');
    expectStatus(request('POST', '/auth/password-reset/confirm', ['reset_token' => $preChangeReset, 'password' => $rejectedPassword]), 422, 'password change invalidated the prior reset link');
    $deactivatePath = '/auth/invitations/' . $created[1]['invite_id'] . '/account';
    expectStatus(request('DELETE', $deactivatePath, null, $resetCookie, $resetCsrf), 403, 'member cannot deactivate an invited account');
    expectStatus(request('DELETE', $deactivatePath, null, $ownerCookie, $ownerCsrf), 204, 'inviting owner can deactivate an accepted account');
    expectStatus(request('GET', '/me', null, $resetCookie), 401, 'deactivation revokes the member session');
    expectStatus(request('DELETE', $deactivatePath, null, $ownerCookie, $ownerCsrf), 404, 'already deactivated account');
    echo "HTTP email change security passed\n";

    // 7. Rate limiting tells the client how long to wait.
    $limited = null;
    for ($i = 0; $i < 6 && $limited === null; $i++) {
        $attempt = request('POST', '/auth/password-reset/request', ['email' => 'nobody-' . $suffix . '@example.test']);
        if ($attempt[0] === 429) $limited = $attempt;
    }
    check($limited !== null, 'password reset requests were never rate limited');
    check(($limited[1]['error']['code'] ?? '') === 'RATE_LIMITED', 'unexpected rate-limit error code');
    check(preg_match('/^Retry-After:\s*(\d+)\s*$/mi', $limited[3], $retryAfter) === 1 && (int) $retryAfter[1] > 0 && (int) $retryAfter[1] <= 600, 'rate-limited response has no valid Retry-After header');
    check(($limited[1]['error']['details'] ?? null) === [['field' => 'retry_after_seconds', 'message' => $retryAfter[1]]], 'rate-limit details do not match Retry-After');
    check(preg_match('/^Too many attempts\. Try again in \d+ (second|minute)s?\.$/', (string) ($limited[1]['error']['message'] ?? '')) === 1, 'rate-limit message does not name the wait');
    echo "HTTP rate-limit Retry-After passed\n";
} finally {
    proc_terminate($process);
    proc_close($process);
    // Only temporary server files are removed; the disposable database belongs to the caller.
    foreach (glob($tmp . '/rate-limit/*') ?: [] as $file) unlink($file);
    if (is_dir($tmp . '/rate-limit')) rmdir($tmp . '/rate-limit');
    if (is_file($tmp . '/server.log')) unlink($tmp . '/server.log');
    if (is_file($tmp . '/mail.log')) unlink($tmp . '/mail.log');
    rmdir($tmp);
}
