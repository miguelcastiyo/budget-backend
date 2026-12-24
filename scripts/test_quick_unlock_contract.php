<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';

// Static contract canaries keep this check runnable in CI without requiring a
// production credential, a browser authenticator, or a database account.
$root = dirname(__DIR__);
$fail = static function (string $message): never { throw new RuntimeException($message); };
$read = static function (string $path) use ($root, $fail): string {
    $contents = @file_get_contents($root . '/' . $path);
    if ($contents === false) $fail('missing Quick Unlock contract file: ' . $path);
    return $contents;
};

$service = $read('src/Privacy/QuickUnlockService.php');
$relyingParty = $read('src/Security/WebAuthnRelyingParty.php');
$schema = $read('schema.sql');
$openapi = $read('openapi.yaml');

if (!str_contains($service, "gmdate('Y-m-d H:i:s'")) $fail('challenge expiry is not UTC-based');
if (preg_match('/\bdate\s*\(/', $service)) $fail('Quick Unlock uses a local-time date function');
// Relying-party validation is shared with passkey sign-in in WebAuthnRelyingParty.
foreach (['WEBAUTHN_RP_ID_NOT_CONFIGURED', 'WEBAUTHN_ORIGIN_NOT_CONFIGURED', 'WEBAUTHN_ORIGIN_INVALID', 'APP_ENV'] as $term) {
    if (!str_contains($relyingParty, $term)) $fail('production WebAuthn fail-closed check is missing: ' . $term);
}
if (!str_contains($service, '$this->relyingParty->rpId()') || !str_contains($service, '$this->relyingParty->ceremonyFactory()')) $fail('Quick Unlock does not use the shared WebAuthn relying party');
foreach (['vault_quick_unlock_credentials', 'webauthn_challenges', 'idx_quick_unlock_user_device_status', 'idx_webauthn_challenges_lookup'] as $term) {
    if (!str_contains($schema, $term)) $fail('Quick Unlock schema contract is missing: ' . $term);
}
foreach (['/me/vault/quick-unlock', '/me/vault/quick-unlock/assertion/complete', '/me/devices/{device_id}'] as $term) {
    if (!str_contains($openapi, $term)) $fail('OpenAPI Quick Unlock contract is missing: ' . $term);
}
if (!str_contains($schema, 'CREATE TABLE vault_quick_unlock_credentials (')) $fail('Quick Unlock table is missing from schema.sql');
$quickUnlockService = $read('src/Privacy/QuickUnlockService.php');
if (!str_contains($quickUnlockService, "AuthenticatorSelectionCriteria::create('platform', 'required', 'required')")) $fail('Quick Unlock registration must require a platform resident credential');
if (!str_contains($quickUnlockService, 'activeForDevice($auth->userId(),(string)($auth->deviceId ?: $auth->sessionId))')) $fail('Quick Unlock assertions are not scoped to the authenticated device');
// Synced credential managers keep one passkey per RP ID + user.id, so each
// device's Quick Unlock credential needs its own user.id or enrolling a second
// device replaces the first device's credential.
$handleA = \App\Privacy\QuickUnlockService::userHandle(7, 'dev_mac');
$handleB = \App\Privacy\QuickUnlockService::userHandle(7, 'dev_iphone');
if ($handleA === $handleB) $fail('Quick Unlock user.id is shared across devices; enrolling one device would replace another in a synced keychain');
if ($handleA !== \App\Privacy\QuickUnlockService::userHandle(7, 'dev_mac')) $fail('Quick Unlock user.id is not stable for one device');
if ($handleA === \App\Privacy\QuickUnlockService::userHandle(8, 'dev_mac')) $fail('Quick Unlock user.id is shared across accounts');
if (strlen($handleA) !== 32) $fail('Quick Unlock user.id must be 32 bytes');
if (!str_contains($quickUnlockService, 'self::userHandle($auth->userId(), (string) ($auth->deviceId ?: $auth->sessionId))')) $fail('Quick Unlock registration does not use the per-device user.id');
if (!str_contains($quickUnlockService, 'getPublicKeyCredentialDescriptor()')) $fail('Quick Unlock assertion descriptors do not preserve stored transports');
if (!str_contains($schema, 'UNIQUE KEY uq_quick_unlock_credential_id (credential_id)')) $fail('Quick Unlock credential identity is not unique');
if (!str_contains($schema, 'KEY idx_quick_unlock_user_device_status (user_id, device_id, status)')) $fail('Quick Unlock device-scoped lookup index is missing');
$sample = random_bytes(32);
$encoded = rtrim(strtr(base64_encode($sample), '+/', '-_'), '=');
$decoded = App\Security\WebAuthnRelyingParty::binary($encoded, 'prf_input', 32, 32);
if (!hash_equals($sample, $decoded)) $fail('base64url PRF input decoding failed');
// The browser only returns a PRF output when an evalByCredential key equals an allowCredentials
// id. This runs the installed webauthn-lib, so a library change in how it encodes either side
// fails here and not on a phone. (webauthn-lib 5.3.19 started encoding the key itself, and the
// already-encoded id we passed became a key no credential matched.)
$prfInputs = [];
$credentials = [];
foreach ([random_bytes(16), random_bytes(32) . "\xfb\xff"] as $rawId) {
    $prfInputs[App\Security\WebAuthnRelyingParty::b64($rawId)] = random_bytes(32);
    $credentials[] = ['descriptor' => Webauthn\PublicKeyCredentialDescriptor::create('public-key', $rawId, ['internal']), 'prf_input' => $prfInputs[App\Security\WebAuthnRelyingParty::b64($rawId)]];
}
$requestOptions = App\Privacy\QuickUnlockService::assertionRequestOptions(random_bytes(32), 'localhost', $credentials);
$browserJson = json_decode((new App\Security\WebAuthnRelyingParty(App\Core\Config::load($root)))->serialize($requestOptions), true, 512, JSON_THROW_ON_ERROR);
$allowIds = array_map(static fn (array $item): string => (string) $item['id'], $browserJson['allowCredentials'] ?? []);
$evalByCredential = $browserJson['extensions']['prf']['evalByCredential'] ?? [];
sort($allowIds);
$evalKeys = array_map('strval', array_keys($evalByCredential));
sort($evalKeys);
$expectedIds = array_keys($prfInputs);
sort($expectedIds);
if ($allowIds !== $expectedIds) $fail('Quick Unlock allowCredentials ids are not the base64url credential ids: ' . json_encode($allowIds));
if ($evalKeys !== $allowIds) $fail('Quick Unlock evalByCredential keys do not match allowCredentials ids, so the browser returns no PRF output: ' . json_encode(['allow' => $allowIds, 'evalByCredential' => $evalKeys]));
foreach ($prfInputs as $id => $input) {
    $first = $evalByCredential[$id]['first'] ?? null;
    if (!is_string($first) || !hash_equals($input, App\Security\WebAuthnRelyingParty::binary($first, 'prf_input', 32, 32))) $fail('Quick Unlock evalByCredential does not carry the stored PRF input for ' . $id);
}
// Production must fail closed when relying-party settings are missing.
putenv('APP_ENV=production'); putenv('WEBAUTHN_RP_ID='); putenv('WEBAUTHN_ALLOWED_ORIGINS=');
foreach (['rpId' => 'WEBAUTHN_RP_ID_NOT_CONFIGURED', 'origins' => 'WEBAUTHN_RP_ID_NOT_CONFIGURED'] as $method => $code) {
    try { (new App\Security\WebAuthnRelyingParty(App\Core\Config::load($root)))->{$method}(); $fail("production {$method} did not fail closed"); }
    catch (App\Http\HttpException $e) { if ($e->status !== 500) $fail("production {$method} returned {$e->status}"); }
}
putenv('WEBAUTHN_RP_ID=budget.example.com');
try { (new App\Security\WebAuthnRelyingParty(App\Core\Config::load($root)))->origins(); $fail('production origins did not fail closed'); }
catch (App\Http\HttpException $e) { if ($e->errorCode !== 'WEBAUTHN_ORIGIN_NOT_CONFIGURED') $fail('production origins error: ' . $e->errorCode); }
putenv('WEBAUTHN_ALLOWED_ORIGINS=https://evil.example.net');
try { (new App\Security\WebAuthnRelyingParty(App\Core\Config::load($root)))->origins(); $fail('foreign production origin was accepted'); }
catch (App\Http\HttpException $e) { if ($e->errorCode !== 'WEBAUTHN_ORIGIN_INVALID') $fail('foreign origin error: ' . $e->errorCode); }
putenv('APP_ENV'); putenv('WEBAUTHN_RP_ID'); putenv('WEBAUTHN_ALLOWED_ORIGINS');
echo "Quick Unlock contract tests passed\n";
