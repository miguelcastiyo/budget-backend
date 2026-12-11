<?php

declare(strict_types=1);

/**
 * Test-only WebAuthn authenticator: a P-256 key in memory that produces real
 * "none"-attestation registrations and signed assertions, so tests run the
 * library's actual ceremony checks (origin, RP ID hash, challenge, UV flag,
 * signature, counter) without a browser. Never use outside tests.
 */
final class SoftwareAuthenticator
{
    private const FLAG_UP = 0x01;
    private const FLAG_UV = 0x04;
    private const FLAG_BE = 0x08;
    private const FLAG_BS = 0x10;
    private const FLAG_AT = 0x40;

    public readonly string $credentialId;
    public ?string $userHandle = null;
    private OpenSSLAsymmetricKey $key;
    private int $counter = 0;

    public function __construct(
        private readonly string $rpId = 'localhost',
        private readonly string $origin = 'http://localhost:3000',
        private readonly bool $synced = true
    ) {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        if ($key === false) throw new RuntimeException('Could not create a P-256 test key');
        $this->key = $key;
        $this->credentialId = random_bytes(32);
    }

    /** Answers navigator.credentials.create() for the server's creation options (JSON array). */
    public function register(array $options, array $overrides = []): array
    {
        $this->userHandle = self::b64decode((string) $options['user']['id']);
        $clientData = json_encode([
            'type' => 'webauthn.create',
            'challenge' => (string) $options['challenge'],
            'origin' => $overrides['origin'] ?? $this->origin,
            'crossOrigin' => false,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $authData = $this->authData($overrides['rp_id'] ?? (string) ($options['rp']['id'] ?? $this->rpId), self::FLAG_AT, $this->attestedCredentialData());
        $attestation = self::cborMap([
            ['fmt', 'none'],
            ['attStmt', ['__map' => []]],
            ['authData', ['__bytes' => $authData]],
        ]);

        return [
            'id' => self::b64($this->credentialId),
            'rawId' => self::b64($this->credentialId),
            'type' => 'public-key',
            'response' => [
                'clientDataJSON' => self::b64($clientData),
                'attestationObject' => self::b64($attestation),
                'transports' => ['internal', 'hybrid'],
            ],
            'clientExtensionResults' => new stdClass(),
        ];
    }

    /**
     * Answers navigator.credentials.get() for the server's request options.
     * Overrides: origin, rp_id, user_handle (bytes or '' to omit), tamper (bool), no_uv (bool).
     */
    public function assert(array $options, array $overrides = []): array
    {
        $clientData = json_encode([
            'type' => 'webauthn.get',
            'challenge' => (string) $options['challenge'],
            'origin' => $overrides['origin'] ?? $this->origin,
            'crossOrigin' => false,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $this->counter++;
        $authData = $this->authData($overrides['rp_id'] ?? (string) ($options['rpId'] ?? $this->rpId), 0, '', !empty($overrides['no_uv']));
        openssl_sign($authData . hash('sha256', $clientData, true), $signature, $this->key, OPENSSL_ALGO_SHA256);
        if (!empty($overrides['tamper'])) $signature[strlen($signature) - 1] = chr(ord($signature[strlen($signature) - 1]) ^ 0x01);
        $userHandle = array_key_exists('user_handle', $overrides) ? $overrides['user_handle'] : $this->userHandle;

        $response = [
            'clientDataJSON' => self::b64($clientData),
            'authenticatorData' => self::b64($authData),
            'signature' => self::b64($signature),
        ];
        if ($userHandle !== null && $userHandle !== '') $response['userHandle'] = self::b64($userHandle);

        return [
            'id' => self::b64($this->credentialId),
            'rawId' => self::b64($this->credentialId),
            'type' => 'public-key',
            'response' => $response,
            'clientExtensionResults' => new stdClass(),
        ];
    }

    public function counter(): int
    {
        return $this->counter;
    }

    public static function b64(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    public static function b64decode(string $value): string
    {
        $padded = strtr($value, '-_', '+/');
        return (string) base64_decode($padded . str_repeat('=', (4 - strlen($padded) % 4) % 4), true);
    }

    private function authData(string $rpId, int $extraFlags, string $attested, bool $noUv = false): string
    {
        $flags = self::FLAG_UP | ($noUv ? 0 : self::FLAG_UV) | $extraFlags;
        if ($this->synced) $flags |= self::FLAG_BE | self::FLAG_BS;
        return hash('sha256', $rpId, true) . chr($flags) . pack('N', $this->counter) . $attested;
    }

    private function attestedCredentialData(): string
    {
        $details = openssl_pkey_get_details($this->key);
        $x = str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT);
        $y = str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT);
        // COSE_Key: kty=EC2(2), alg=ES256(-7), crv=P-256(1), x, y.
        $cose = self::cborMap([[1, 2], [3, -7], [-1, 1], [-2, ['__bytes' => $x]], [-3, ['__bytes' => $y]]]);
        return str_repeat("\0", 16) . pack('n', strlen($this->credentialId)) . $this->credentialId . $cose;
    }

    /** Minimal CBOR encoder for the shapes WebAuthn needs: maps, text, bytes, integers. */
    private static function cborMap(array $pairs): string
    {
        $out = self::cborHead(5, count($pairs));
        foreach ($pairs as [$key, $value]) $out .= self::cbor($key) . self::cbor($value);
        return $out;
    }

    private static function cbor(mixed $value): string
    {
        if (is_int($value)) return $value >= 0 ? self::cborHead(0, $value) : self::cborHead(1, -1 - $value);
        if (is_string($value)) return self::cborHead(3, strlen($value)) . $value;
        if (is_array($value) && array_key_exists('__bytes', $value)) return self::cborHead(2, strlen($value['__bytes'])) . $value['__bytes'];
        if (is_array($value) && array_key_exists('__map', $value)) return self::cborMap($value['__map']);
        throw new InvalidArgumentException('Unsupported CBOR value');
    }

    private static function cborHead(int $major, int $length): string
    {
        $type = $major << 5;
        if ($length < 24) return chr($type | $length);
        if ($length < 0x100) return chr($type | 24) . chr($length);
        if ($length < 0x10000) return chr($type | 25) . pack('n', $length);
        return chr($type | 26) . pack('N', $length);
    }
}
