<?php

declare(strict_types=1);

namespace App\Auth;

use App\Core\Config;
use App\Http\HttpException;
use App\Http\Request;
use App\Http\Response;
use App\Privacy\RecentAuthGuard;
use App\Security\AuditLogger;
use App\Security\WebAuthnRelyingParty;
use App\Support\Str;
use PDO;
use Throwable;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\AuthenticatorAssertionResponseValidator;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\AuthenticatorAttestationResponseValidator;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\CredentialRecord;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialParameters;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\PublicKeyCredentialUserEntity;

/**
 * Passkey sign-in: discoverable WebAuthn credentials that create a session.
 *
 * Passkeys are an add-on. They are deliberately not auth methods in
 * AuthMethodService, so they never count toward the "last sign-in method"
 * rule: every account keeps a password or Google as its way back in.
 *
 * Only public keys, counters and metadata are stored. Audit events carry ids,
 * never credential bytes, challenges or user handles.
 */
final class PasskeyService
{
    public const MAX_PER_USER = 10;
    public const NOT_RECOGNIZED = 'PASSKEY_NOT_RECOGNIZED';

    private const PURPOSE_REGISTRATION = 'registration';
    private const PURPOSE_AUTHENTICATION = 'authentication';
    private const PURPOSE_REAUTHENTICATION = 'reauthentication';
    private const NAME_MAX = 80;

    public function __construct(
        private readonly PDO $pdo,
        private readonly Config $config,
        private readonly PasskeyRepository $passkeys,
        private readonly WebAuthnRelyingParty $relyingParty,
        private readonly RecentAuthGuard $recentAuth,
        private readonly SessionIssuer $sessions,
        private readonly AuditLogger $audit
    ) {
    }

    /** @return array{passkeys:list<array<string,mixed>>,max_passkeys:int} */
    public function list(AuthContext $auth): array
    {
        $this->interactive($auth);
        return [
            'passkeys' => array_map(fn(array $row): array => $this->toApi($row), $this->passkeys->listForUser($auth->userId())),
            'max_passkeys' => self::MAX_PER_USER,
        ];
    }

    public function registrationOptions(AuthContext $auth): array
    {
        $this->interactive($auth);
        $this->recentAuth->requireRecentInteractiveSession($auth);
        $existing = $this->passkeys->listForUser($auth->userId());
        if (count($existing) >= self::MAX_PER_USER) {
            throw new HttpException(409, 'PASSKEY_LIMIT_REACHED', 'Remove a passkey before adding another');
        }

        // One random handle per user: authenticators replace a credential for the
        // same RP and handle, and the handle never reveals the user id or email.
        $userHandle = $this->passkeys->userHandleForUser($auth->userId()) ?? random_bytes(32);
        $email = trim((string) ($auth->user['email'] ?? ''));
        $displayName = trim((string) ($auth->user['display_name'] ?? '')) ?: ($email ?: 'Budget user');
        // user.name is the email so the passkey is distinguishable from the
        // Quick Unlock credential (named after the display name) in the OS picker.
        $user = PublicKeyCredentialUserEntity::create($email !== '' ? $email : $displayName, $userHandle, $displayName);
        $exclude = array_map(
            fn(array $row) => $this->record($row)->getPublicKeyCredentialDescriptor(),
            $existing
        );
        $challenge = random_bytes(32);
        $ttl = $this->relyingParty->challengeTtl();
        $options = PublicKeyCredentialCreationOptions::create(
            $this->relyingParty->rpEntity(),
            $user,
            $challenge,
            [PublicKeyCredentialParameters::createPk(-7), PublicKeyCredentialParameters::createPk(-257)],
            AuthenticatorSelectionCriteria::create(null, 'required', 'required'),
            PublicKeyCredentialCreationOptions::ATTESTATION_CONVEYANCE_PREFERENCE_NONE,
            $exclude,
            $ttl * 1000
        );

        return $this->saveOptions(self::PURPOSE_REGISTRATION, $auth->userId(), $auth->sessionId, $challenge, $options, $ttl);
    }

    public function registrationComplete(AuthContext $auth, Request $request, array $payload): array
    {
        $this->interactive($auth);
        $this->recentAuth->requireRecentInteractiveSession($auth);
        $name = $this->name($payload['name'] ?? null);
        $challenge = $this->passkeys->consumeChallenge($this->challengeId($payload), self::PURPOSE_REGISTRATION, $auth->userId(), $auth->sessionId);
        if ($challenge === null) {
            throw new HttpException(422, 'WEBAUTHN_CHALLENGE_INVALID', 'WebAuthn challenge is invalid or expired');
        }
        $credential = $this->relyingParty->credential($payload);

        try {
            if (!$credential->response instanceof AuthenticatorAttestationResponse) throw new \RuntimeException('Invalid attestation response');
            $options = $this->relyingParty->deserialize((string) $challenge['options_json'], PublicKeyCredentialCreationOptions::class);
            $record = AuthenticatorAttestationResponseValidator::create($this->relyingParty->ceremonyFactory()->creationCeremony())
                ->check($credential->response, $options, $this->relyingParty->rpId());
        } catch (Throwable) {
            throw new HttpException(422, 'WEBAUTHN_VERIFICATION_FAILED', 'WebAuthn verification failed');
        }

        $passkeyId = Str::randomId('pk');
        (new SessionTransaction($this->pdo))->withRecentAuth($auth, $this->recentAuth, function () use ($auth, $request, $record, $passkeyId, $name): void {
            if ($this->passkeys->countForUser($auth->userId()) >= self::MAX_PER_USER) {
                throw new HttpException(409, 'PASSKEY_LIMIT_REACHED', 'Remove a passkey before adding another');
            }
            if ($this->passkeys->credentialExists($record->publicKeyCredentialId)) {
                throw new HttpException(409, 'PASSKEY_ALREADY_REGISTERED', 'This passkey is already registered');
            }
            $this->passkeys->insert([
                'passkey_id' => $passkeyId,
                'user_id' => $auth->userId(),
                'credential_id' => $record->publicKeyCredentialId,
                'credential_record' => $this->relyingParty->serialize($record),
                'signature_counter' => $record->counter,
                'user_handle' => $record->userHandle,
                'name' => $name,
                'backup_eligible' => $record->backupEligible === true,
                'backed_up' => $record->backupStatus === true,
            ]);
            $this->audit->record(
                $request,
                $auth->userId(),
                $auth->authType,
                'passkey.registered',
                'passkey',
                $passkeyId,
                []
            );
        });

        foreach ($this->passkeys->listForUser($auth->userId()) as $row) {
            if ((string) $row['passkey_id'] === $passkeyId) return $this->toApi($row);
        }
        throw new HttpException(500, 'INTERNAL_ERROR', 'Passkey was not found after registration');
    }

    public function delete(AuthContext $auth, Request $request, string $passkeyId): void
    {
        $this->interactive($auth);
        $this->recentAuth->requireRecentInteractiveSession($auth);
        (new SessionTransaction($this->pdo))->withRecentAuth($auth, $this->recentAuth, function () use ($auth, $request, $passkeyId): void {
            if (!$this->passkeys->delete($auth->userId(), $passkeyId)) {
                throw new HttpException(404, 'PASSKEY_NOT_FOUND', 'Passkey not found');
            }
            $this->audit->record(
                $request,
                $auth->userId(),
                $auth->authType,
                'passkey.removed',
                'passkey',
                $passkeyId,
                []
            );
        });
    }

    /** Options for a usernameless sign-in: no allowCredentials, so the OS offers every passkey for this site. */
    public function signInOptions(): array
    {
        $challenge = random_bytes(32);
        $ttl = $this->signInChallengeTtl();
        $options = PublicKeyCredentialRequestOptions::create($challenge, $this->relyingParty->rpId(), [], 'required', $ttl * 1000);
        return $this->saveOptions(self::PURPOSE_AUTHENTICATION, null, null, $challenge, $options, $ttl);
    }

    public function signIn(Request $request, array $payload): Response
    {
        $clientType = (string) ($payload['client_type'] ?? 'web');
        if (!in_array($clientType, ['web', 'native'], true)) {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Request validation failed', [
                ['field' => 'client_type', 'message' => 'must be web or native'],
            ]);
        }
        $this->sessions->requireWebOrigin($request, $clientType);
        $challengeId = $this->challengeId($payload);
        $credential = $this->relyingParty->credential($payload);

        $challenge = $this->passkeys->consumeChallenge($challengeId, self::PURPOSE_AUTHENTICATION, null, null);
        if ($challenge === null) $this->signInFailed();
        if (!$credential->response instanceof AuthenticatorAssertionResponse) $this->signInFailed();

        $row = $this->passkeys->findByCredentialId($credential->rawId);
        if ($row === null) {
            // Distinct so the client can explain it, e.g. the Quick Unlock key was
            // picked. Credential ids are random, so this reveals nothing about accounts.
            throw new HttpException(401, self::NOT_RECOGNIZED, 'This passkey is not set up for sign-in');
        }
        $responseHandle = (string) ($credential->response->userHandle ?? '');
        if ($responseHandle === '' || !hash_equals((string) $row['user_handle'], $responseHandle)) $this->signInFailed();

        $userId = (int) $row['user_id'];
        $transaction = new SessionTransaction($this->pdo);
        $session = $transaction->run(function () use ($transaction, $userId, $row, $credential, $challenge, $clientType, $request): array {
            $transaction->lockAccount($userId);
            $current = $this->passkeys->findByCredentialId($credential->rawId, forUpdate: true);
            if ($current === null || (int) $current['id'] !== (int) $row['id']) {
                $this->signInFailed();
            }
            $this->verifyAssertion($current, $credential, (string) $challenge['options_json'], null);
            $session = $this->sessions->create($userId, $clientType, $request);
            $this->audit->record(
                $request,
                $userId,
                'session',
                'session.passkey_signin',
                'passkey',
                (string) $current['passkey_id'],
                ['method' => 'passkey']
            );
            return $session;
        });
        return $this->sessions->respond($userId, $session, $clientType);
    }

    public function reauthOptions(AuthContext $auth): array
    {
        $this->interactive($auth);
        $rows = $this->passkeys->listForUser($auth->userId());
        if ($rows === []) {
            throw new HttpException(409, 'PASSKEY_NOT_REGISTERED', 'No passkey is registered for this account');
        }
        $challenge = random_bytes(32);
        $ttl = $this->relyingParty->challengeTtl();
        $allow = array_map(fn(array $row) => $this->record($row)->getPublicKeyCredentialDescriptor(), $rows);
        $options = PublicKeyCredentialRequestOptions::create($challenge, $this->relyingParty->rpId(), $allow, 'required', $ttl * 1000);
        return $this->saveOptions(self::PURPOSE_REAUTHENTICATION, $auth->userId(), $auth->sessionId, $challenge, $options, $ttl);
    }

    /** Consume the challenge before the transaction so a failed assertion cannot reuse it. */
    public function prepareReauthentication(AuthContext $auth, array $payload): array
    {
        $this->interactive($auth);
        $challengeId = $this->challengeId($payload);
        $credential = $this->relyingParty->credential($payload);
        $challenge = $this->passkeys->consumeChallenge($challengeId, self::PURPOSE_REAUTHENTICATION, $auth->userId(), $auth->sessionId);
        if ($challenge === null || !$credential->response instanceof AuthenticatorAssertionResponse) {
            throw new HttpException(401, 'REAUTH_VERIFICATION_FAILED', 'Account verification failed');
        }
        return [$credential, (string) $challenge['options_json']];
    }

    /** The caller holds the account and session locks until the proof commits. */
    public function verifyReauthentication(AuthContext $auth, array $assertion): void
    {
        [$credential, $options] = $assertion;
        $row = $this->passkeys->findByCredentialId($credential->rawId, forUpdate: true);
        if ($row === null || (int) $row['user_id'] !== $auth->userId()) {
            throw new HttpException(401, 'REAUTH_VERIFICATION_FAILED', 'Account verification failed');
        }
        try {
            $this->verifyAssertion($row, $credential, $options, (string) $row['user_handle'], 'Account verification failed');
        } catch (HttpException) {
            throw new HttpException(401, 'REAUTH_VERIFICATION_FAILED', 'Account verification failed');
        }
    }

    private function verifyAssertion(array $row, PublicKeyCredential $credential, string $optionsJson, ?string $userHandle, string $failure = 'Passkey sign-in failed'): void
    {
        try {
            /** @var AuthenticatorAssertionResponse $response */
            $response = $credential->response;
            $options = $this->relyingParty->deserialize($optionsJson, PublicKeyCredentialRequestOptions::class);
            $updated = AuthenticatorAssertionResponseValidator::create($this->relyingParty->ceremonyFactory()->requestCeremony())
                ->check($this->record($row), $response, $options, $this->relyingParty->rpId(), $userHandle);
        } catch (Throwable) {
            throw new HttpException(401, 'UNAUTHENTICATED', $failure);
        }
        $this->passkeys->recordUse((string) $row['passkey_id'], $this->relyingParty->serialize($updated), $updated->counter, $response->authenticatorData->isBackedUp());
    }

    private function record(array $row): CredentialRecord
    {
        $record = $this->relyingParty->deserialize((string) $row['credential_record'], CredentialRecord::class);
        if (!$record instanceof CredentialRecord) throw new \RuntimeException('Invalid stored passkey');
        return $record;
    }

    private function saveOptions(string $purpose, ?int $userId, ?string $sessionId, string $challenge, object $options, int $ttl): array
    {
        $json = $this->relyingParty->serialize($options);
        $challengeId = Str::randomId('pkc');
        $this->passkeys->createChallenge($challengeId, $purpose, $userId, $sessionId, $challenge, $json, gmdate('Y-m-d H:i:s', time() + $ttl));
        $out = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        $out['challenge_id'] = $challengeId;
        return $out;
    }

    /** Sign-in waits on the user (autofill), so it may outlive the ceremony TTL used elsewhere. */
    private function signInChallengeTtl(): int
    {
        $ttl = $this->config->getInt('PASSKEY_SIGNIN_CHALLENGE_TTL_SECONDS', 300);
        if ($ttl < 1 || $ttl > 600) throw new HttpException(500, 'WEBAUTHN_CHALLENGE_TTL_INVALID', 'WebAuthn challenge TTL is invalid');
        return $ttl;
    }

    private function challengeId(array $payload): string
    {
        $id = $payload['challenge_id'] ?? null;
        if (!is_string($id) || preg_match('/^pkc_[a-f0-9]{20}$/', $id) !== 1) {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Request validation failed', [
                ['field' => 'challenge_id', 'message' => 'is required'],
            ]);
        }
        return $id;
    }

    private function name(mixed $value): string
    {
        if ($value === null) return 'Passkey';
        if (!is_string($value)) {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Request validation failed', [['field' => 'name', 'message' => 'must be a string']]);
        }
        $name = trim((string) preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', $value));
        if ($name === '') return 'Passkey';
        if (mb_strlen($name) > self::NAME_MAX) {
            throw new HttpException(422, 'VALIDATION_ERROR', 'Request validation failed', [['field' => 'name', 'message' => 'must be at most 80 characters']]);
        }
        return $name;
    }

    private function interactive(AuthContext $auth): void
    {
        if ($auth->authType !== 'session' || $auth->sessionId === null) {
            throw new HttpException(403, 'SESSION_REQUIRED', 'Interactive session required');
        }
    }

    private function signInFailed(): never
    {
        throw new HttpException(401, 'UNAUTHENTICATED', 'Passkey sign-in failed');
    }

    private function toApi(array $row): array
    {
        $iso = static fn(mixed $value): ?string => $value === null ? null : gmdate('Y-m-d\TH:i:s\Z', (int) strtotime((string) $value . ' UTC'));
        return [
            'passkey_id' => (string) $row['passkey_id'],
            'name' => (string) $row['name'],
            'created_at' => $iso($row['created_at']),
            'last_used_at' => $iso($row['last_used_at'] ?? null),
            'synced' => (int) $row['backed_up'] === 1,
        ];
    }
}
