<?php

declare(strict_types=1);

namespace App\Security;

use App\Core\Config;
use App\Http\HttpException;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\SerializerInterface;
use Throwable;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use Webauthn\Denormalizer\WebauthnSerializerFactory;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialRpEntity;

/**
 * Relying-party configuration and helpers shared by every WebAuthn ceremony
 * (Quick Unlock and passkey sign-in), so origin and RP ID validation exist once.
 *
 * Production fails closed: a missing WEBAUTHN_RP_ID or WEBAUTHN_ALLOWED_ORIGINS
 * (APP_ENV=production) is a 500, never a silent localhost default.
 */
final class WebAuthnRelyingParty
{
    private ?SerializerInterface $serializer = null;

    public function __construct(private readonly Config $config)
    {
    }

    public function rpId(): string
    {
        $value = trim((string) ($this->config->get('WEBAUTHN_RP_ID') ?? ''));
        if ($value === '') {
            if ($this->production()) throw new HttpException(500, 'WEBAUTHN_RP_ID_NOT_CONFIGURED', 'WebAuthn RP ID is not configured');
            return 'localhost';
        }
        if (str_contains($value, '://') || str_contains($value, '*') || str_contains($value, '/')) {
            throw new HttpException(500, 'WEBAUTHN_RP_ID_INVALID', 'WebAuthn RP ID is invalid');
        }
        return strtolower($value);
    }

    public function rpEntity(): PublicKeyCredentialRpEntity
    {
        return PublicKeyCredentialRpEntity::create($this->config->get('WEBAUTHN_RP_NAME', 'Budget') ?? 'Budget', $this->rpId());
    }

    /** @return list<string> */
    public function origins(): array
    {
        $value = trim((string) ($this->config->get('WEBAUTHN_ALLOWED_ORIGINS') ?? ''));
        $production = $this->production();
        if ($value === '') {
            if ($production) throw new HttpException(500, 'WEBAUTHN_ORIGIN_NOT_CONFIGURED', 'WebAuthn origin is not configured');
            return ['http://localhost:3000', 'http://127.0.0.1:3000'];
        }
        $origins = array_values(array_filter(array_map('trim', explode(',', $value))));
        if ($origins === [] || count($origins) !== count(array_unique($origins))) {
            throw new HttpException(500, 'WEBAUTHN_ORIGIN_INVALID', 'WebAuthn origin is invalid');
        }
        $rpId = $this->rpId();
        foreach ($origins as $origin) {
            $parts = parse_url($origin);
            $host = strtolower((string) ($parts['host'] ?? ''));
            $scheme = strtolower((string) ($parts['scheme'] ?? ''));
            if ($host === '' || !in_array($scheme, ['http', 'https'], true) || str_contains($origin, '*') || isset($parts['path']) && $parts['path'] !== '' || isset($parts['query']) || isset($parts['fragment']) || isset($parts['user']) || isset($parts['pass'])) {
                throw new HttpException(500, 'WEBAUTHN_ORIGIN_INVALID', 'WebAuthn origin is invalid');
            }
            if ($production && ($scheme !== 'https' || in_array($host, ['localhost', '127.0.0.1', '::1'], true) || !($host === $rpId || str_ends_with($host, '.' . $rpId)))) {
                throw new HttpException(500, 'WEBAUTHN_ORIGIN_INVALID', 'WebAuthn production origin is invalid');
            }
        }
        return $origins;
    }

    public function ceremonyFactory(): CeremonyStepManagerFactory
    {
        $factory = new CeremonyStepManagerFactory();
        $factory->setAllowedOrigins($this->origins());
        return $factory;
    }

    /** Challenge lifetime in seconds (WEBAUTHN_CHALLENGE_TTL_SECONDS, 1-300). */
    public function challengeTtl(): int
    {
        $ttl = $this->config->getInt('WEBAUTHN_CHALLENGE_TTL_SECONDS', 60);
        if ($ttl < 1 || $ttl > 300) throw new HttpException(500, 'WEBAUTHN_CHALLENGE_TTL_INVALID', 'WebAuthn challenge TTL is invalid');
        return $ttl;
    }

    public function serialize(object $value): string
    {
        return $this->serializer()->serialize($value, 'json', [AbstractObjectNormalizer::SKIP_NULL_VALUES => true]);
    }

    public function deserialize(string $json, string $class): object
    {
        return $this->serializer()->deserialize($json, $class, 'json');
    }

    /** Parses the browser's PublicKeyCredential JSON from $payload['credential']. */
    public function credential(array $payload): PublicKeyCredential
    {
        if (!isset($payload['credential']) || !is_array($payload['credential'])) throw new HttpException(422, 'VALIDATION_ERROR', 'Credential payload is required');
        try {
            $credential = $this->deserialize(json_encode($payload['credential'], JSON_THROW_ON_ERROR), PublicKeyCredential::class);
            if (!$credential instanceof PublicKeyCredential) throw new \RuntimeException();
            return $credential;
        } catch (Throwable) {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Invalid credential payload');
        }
    }

    /** Decodes a base64url (or base64) field and enforces its byte length. */
    public static function binary(mixed $value, string $field, int $min, int $max): string
    {
        if (!is_string($value) || $value === '') throw new HttpException(422, 'VALIDATION_ERROR', $field . ' is required');
        $encoded = strtr($value, '-_', '+/');
        $remainder = strlen($encoded) % 4;
        if ($remainder !== 0) $encoded .= str_repeat('=', 4 - $remainder);
        $decoded = base64_decode($encoded, true);
        if ($decoded === false || strlen($decoded) < $min || strlen($decoded) > $max) throw new HttpException(422, 'VALIDATION_ERROR', 'Invalid ' . $field);
        return $decoded;
    }

    public static function b64(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private function production(): bool
    {
        return strtolower(trim((string) ($this->config->get('APP_ENV', 'local') ?? 'local'))) === 'production';
    }

    private function serializer(): SerializerInterface
    {
        return $this->serializer ??= (new WebauthnSerializerFactory(new AttestationStatementSupportManager()))->create();
    }
}
