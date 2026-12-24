<?php

declare(strict_types=1);

namespace App\Privacy;

use App\Auth\AuthContext;
use App\Auth\SessionTransaction;
use App\Core\Config;
use App\Http\HttpException;
use App\Http\Request;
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
use Webauthn\AuthenticationExtensions\AuthenticationExtensions;
use Webauthn\AuthenticationExtensions\PseudoRandomFunctionInputExtensionBuilder;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialOptions;
use Webauthn\PublicKeyCredentialDescriptor;
use Webauthn\PublicKeyCredentialParameters;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\PublicKeyCredentialUserEntity;

final class QuickUnlockService
{
    private const PROFILE = 1;
    private const PURPOSE_REG = 'quick_unlock_registration';
    private const PURPOSE_ASSERT = 'quick_unlock_assertion';

    private readonly WebAuthnRelyingParty $relyingParty;

    public function __construct(
        private readonly PDO $pdo,
        Config $config,
        private readonly FinancialPrivacyStateService $states,
        private readonly VaultRepository $vaults,
        private readonly RecentAuthGuard $recentAuth,
        private readonly QuickUnlockRepository $repository,
        private readonly AuditLogger $audit,
        ?WebAuthnRelyingParty $relyingParty = null
    ) {
        $this->relyingParty = $relyingParty ?? new WebAuthnRelyingParty($config);
    }

    public function registrationOptions(AuthContext $auth, Request $request): array
    {
        $this->requireVault($auth);
        $this->recentAuth->requireRecentInteractiveSession($auth);
        $input = WebAuthnRelyingParty::binary($request->input('prf_input'), 'prf_input', 32, 32);
        $challenge = random_bytes(32);
        $rp = $this->relyingParty->rpEntity();
        $displayName = trim((string) ($auth->user['display_name'] ?? ''));
        if ($displayName === '') {
            $displayName = trim((string) ($auth->user['email'] ?? '')) ?: 'Budget user';
        }
        $user = PublicKeyCredentialUserEntity::create($displayName, self::userHandle($auth->userId(), (string) ($auth->deviceId ?: $auth->sessionId)), $displayName);
        $extension = AuthenticationExtensions::create([PseudoRandomFunctionInputExtensionBuilder::create()->withInputs($input)->build()]);
        $options = PublicKeyCredentialCreationOptions::create($rp, $user, $challenge, [PublicKeyCredentialParameters::createPk(-7), PublicKeyCredentialParameters::createPk(-257)], AuthenticatorSelectionCriteria::create('platform', 'required', 'required'), PublicKeyCredentialCreationOptions::ATTESTATION_CONVEYANCE_PREFERENCE_NONE, [], 60000, $extension);
        return $this->saveOptions($auth, self::PURPOSE_REG, $options);
    }

    public function registrationComplete(AuthContext $auth, array $payload): array
    {
        $this->requireVault($auth);
        $this->recentAuth->requireRecentInteractiveSession($auth);
        $challenge = $this->consume($auth, $payload, self::PURPOSE_REG); $options = $this->relyingParty->deserialize($challenge, PublicKeyCredentialCreationOptions::class); $credential = $this->relyingParty->credential($payload);
        try { if (!$credential->response instanceof AuthenticatorAttestationResponse) throw new \RuntimeException('Invalid attestation response'); $factory=$this->relyingParty->ceremonyFactory(); $record=AuthenticatorAttestationResponseValidator::create($factory->creationCeremony())->check($credential->response,$options,$this->relyingParty->rpId()); }
        catch (Throwable) { throw new HttpException(422,'WEBAUTHN_VERIFICATION_FAILED','WebAuthn verification failed'); }
        $wrapped = isset($payload['wrapped_vault_key']) ? $this->wrappedKey($payload['wrapped_vault_key']) : null;
        $status = $wrapped === null ? 'pending' : 'active'; $quickId=Str::randomId('quick');
        $recordJson = $this->relyingParty->serialize($record);
        $prf = ($options->extensions['prf'] ?? null)?->value;
        $prfInput = WebAuthnRelyingParty::binary($prf['eval']['first'] ?? null, 'prf_input', 32, 32);
        if (array_key_exists('prf_input', $payload)
            && !hash_equals($prfInput, WebAuthnRelyingParty::binary($payload['prf_input'], 'prf_input', 32, 32))) {
            throw new HttpException(422, 'VALIDATION_ERROR', 'PRF input must match the registration options');
        }
        (new SessionTransaction($this->pdo))->withRecentAuth($auth, $this->recentAuth, function () use ($auth, $quickId, $credential, $recordJson, $record, $prfInput, $wrapped, $status): void {
            $userId = $auth->userId();
            $deviceId = $auth->deviceId ?: $auth->sessionId;
            $this->repository->insertCredential([
                'quick_unlock_id' => $quickId, 'user_id' => $userId,
                'device_id' => $deviceId, 'credential_id' => $credential->rawId,
                'credential_record' => $recordJson, 'signature_counter' => $record->counter,
                'prf_input' => $prfInput, 'wrapped_vault_key' => $wrapped ?? random_bytes(VaultCryptoProfile::WRAPPED_KEY_BYTES), 'status' => $status,
            ]);
            if ($status === 'active') {
                $this->repository->revokeByDevice($userId, $deviceId, exceptCredential: $quickId);
            }
        });
        return ['quick_unlock_id' => $quickId, 'status' => $status, 'needs_activation' => $status === 'pending', 'profile_version' => self::PROFILE];
    }

    public function assertionOptions(AuthContext $auth): array
    {
        $this->requireVault($auth);
        $rows=$this->repository->activeForDevice($auth->userId(),(string)($auth->deviceId ?: $auth->sessionId)); if ($rows===[]) throw new HttpException(404,'QUICK_UNLOCK_NOT_ENROLLED','Quick Unlock is not enrolled on this device');
        $credentials = [];
        foreach ($rows as $row) {
            $record = $this->relyingParty->deserialize((string) $row['credential_record'], \Webauthn\CredentialRecord::class);
            $credentials[] = ['descriptor' => $record->getPublicKeyCredentialDescriptor(), 'prf_input' => (string) $row['prf_input']];
        }
        $options = self::assertionRequestOptions(random_bytes(32), $this->relyingParty->rpId(), $credentials);
        return $this->saveOptions($auth, self::PURPOSE_ASSERT, $options);
    }

    /**
     * Assertion options that give each allowed credential its own PRF input. The browser matches
     * `evalByCredential` keys to `allowCredentials` ids; a key that matches none means no PRF output
     * and Quick Unlock fails. The builder base64url-encodes the raw credential id itself, so the
     * key is taken from the descriptor's raw id and must not be encoded here.
     *
     * @param list<array{descriptor: PublicKeyCredentialDescriptor, prf_input: string}> $credentials
     */
    public static function assertionRequestOptions(string $challenge, string $rpId, array $credentials): PublicKeyCredentialRequestOptions
    {
        $builder = PseudoRandomFunctionInputExtensionBuilder::create();
        $allow = [];
        foreach ($credentials as $credential) {
            $allow[] = $credential['descriptor'];
            $builder->withCredentialInputs($credential['descriptor']->id, $credential['prf_input']);
        }
        return PublicKeyCredentialRequestOptions::create($challenge, $rpId, $allow, 'required', 60000, AuthenticationExtensions::create([$builder->build()]));
    }

    public function status(AuthContext $auth): array
    {
        $this->requireVault($auth);
        $rows = $this->repository->activeForDevice($auth->userId(), (string) ($auth->deviceId ?: $auth->sessionId));
        foreach ($rows as $row) {
            if ($row['status'] === 'active') {
                return ['status' => 'enrolled', 'quick_unlock_id' => (string) $row['quick_unlock_id'], 'profile_version' => self::PROFILE];
            }
        }
        return ['status' => 'not_enrolled', 'quick_unlock_id' => null, 'profile_version' => self::PROFILE];
    }

    public function assertionComplete(AuthContext $auth, array $payload): array
    {
        $this->requireVault($auth);
        $userId = $auth->userId();
        // Consume outside the transaction so a failed assertion cannot reuse its challenge.
        $challenge = $this->consume($auth, $payload, self::PURPOSE_ASSERT);
        $credential = $this->relyingParty->credential($payload);
        $options = $this->relyingParty->deserialize($challenge, PublicKeyCredentialRequestOptions::class);

        $transaction = new SessionTransaction($this->pdo);
        return $transaction->run(function () use ($transaction, $auth, $userId, $credential, $options, $payload): array {
            $transaction->lockAccount($userId);
            $transaction->lockSession($auth);
            $deviceId = $auth->deviceId ?: $auth->sessionId;
            $row = $this->repository->lockActiveCredential($userId, $deviceId, $credential->rawId);
            if ($row === null) {
                throw new HttpException(403, 'QUICK_UNLOCK_DEVICE_MISMATCH', 'Quick Unlock is not authorized for this device');
            }
            try {
                if (!$credential->response instanceof AuthenticatorAssertionResponse) {
                    throw new \RuntimeException('Invalid assertion response');
                }
                $record = $this->relyingParty->deserialize($row['credential_record'], \Webauthn\CredentialRecord::class);
                $updated = AuthenticatorAssertionResponseValidator::create($this->relyingParty->ceremonyFactory()->requestCeremony())
                    ->check($record, $credential->response, $options, $this->relyingParty->rpId(), $credential->response->userHandle);
            } catch (Throwable) {
                throw new HttpException(422, 'WEBAUTHN_VERIFICATION_FAILED', 'WebAuthn verification failed');
            }

            $id = (string) $row['quick_unlock_id'];
            $updatedJson = $this->relyingParty->serialize($updated);
            $wrapped = (string) $row['wrapped_vault_key'];
            if ($row['status'] === 'pending') {
                $wrapped = $this->wrappedKey($payload['wrapped_vault_key'] ?? null);
                $this->repository->activate($id, $wrapped, $updatedJson, $updated->counter);
                $this->repository->revokeByDevice($userId, $deviceId, exceptCredential: $id);
            } else {
                $this->repository->updateAssertion($id, $updatedJson, $updated->counter);
            }
            return [
                'quick_unlock_id' => $id,
                'profile_version' => self::PROFILE,
                'status' => 'active',
                'prf_input' => WebAuthnRelyingParty::b64((string) $row['prf_input']),
                'wrapped_vault_key' => WebAuthnRelyingParty::b64($wrapped),
            ];
        });
    }

    public function disable(AuthContext $auth, Request $request): void
    {
        $this->interactive($auth);
        $this->recentAuth->requireRecentInteractiveSession($auth);
        $userId = $auth->userId();
        $deviceId = $auth->deviceId ?: $auth->sessionId;
        $revoked = (new SessionTransaction($this->pdo))->withRecentAuth(
            $auth, $this->recentAuth, fn(): int => $this->repository->revokeByDevice($userId, $deviceId)
        );
        if ($revoked > 0) {
            $this->auditRevocation($request, $auth, 'device', $deviceId);
        }
    }

    public function revoke(AuthContext $auth, Request $httpRequest, string $id): void
    {
        $this->interactive($auth);
        $this->recentAuth->requireRecentInteractiveSession($auth);
        (new SessionTransaction($this->pdo))->withRecentAuth($auth, $this->recentAuth, function () use ($auth, $id): void {
            if (!$this->repository->revoke($auth->userId(), $id)) {
                throw new HttpException(404, 'QUICK_UNLOCK_NOT_FOUND', 'Quick Unlock credential not found');
            }
        });
        $this->auditRevocation($httpRequest, $auth, 'quick_unlock', $id);
    }

    private function auditRevocation(Request $httpRequest, AuthContext $auth, string $targetType, string $targetId): void
    {
        $this->audit->recordAfterCommit($httpRequest, $auth->userId(), $auth->authType, 'quick_unlock.revoked', $targetType, $targetId, ['profile_version' => self::PROFILE]);
    }

    /**
     * WebAuthn user.id for a Quick Unlock credential, one per account and device.
     * Synced credential managers (iCloud Keychain, Google Password Manager) keep
     * one passkey per RP ID and user.id and silently replace it when another is
     * created. A single account-wide user.id meant enrolling a second device
     * overwrote the first device's credential, leaving its device-scoped
     * wrapper unusable. Re-enrolling the same device still replaces only its own.
     */
    public static function userHandle(int $userId, string $deviceKey): string
    {
        return hash('sha256', 'budget-quick-unlock-user:' . $userId . ':' . $deviceKey, true);
    }

    private function interactive(AuthContext $auth): void { if($auth->authType!=='session'||$auth->sessionId===null)throw new HttpException(403,'SESSION_REQUIRED','Interactive session required'); }
    private function requireVault(AuthContext $auth): void
    {
        $this->interactive($auth);
        $this->states->requireEncryptedAuthority($auth->userId());
        if ($this->vaults->findByUser($auth->userId()) === null) {
            throw new HttpException(409, 'QUICK_UNLOCK_VAULT_REQUIRED', 'Initialize the Vault before enrolling Quick Unlock');
        }
    }
    private function saveOptions(AuthContext $auth, string $purpose, PublicKeyCredentialOptions $options): array
    {
        $json = $this->relyingParty->serialize($options);
        $expiresAt = gmdate('Y-m-d H:i:s', time() + $this->relyingParty->challengeTtl());
        $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        $data['challenge_id'] = $this->repository->createChallenge($auth->userId(), (string) $auth->sessionId, $purpose, $options->challenge, $json, $expiresAt);
        return $data;
    }

    private function consume(AuthContext $auth, array $payload, string $purpose): string
    {
        $id = (int) ($payload['challenge_id'] ?? 0);
        return $this->repository->consumeChallenge($id, $auth->userId(), (string) $auth->sessionId, $purpose)
            ?? throw new HttpException(422, 'WEBAUTHN_CHALLENGE_INVALID', 'WebAuthn challenge is invalid or expired');
    }

    private function wrappedKey(mixed $value): string
    {
        $bytes = VaultCryptoProfile::WRAPPED_KEY_BYTES;
        return WebAuthnRelyingParty::binary($value, 'wrapped_vault_key', $bytes, $bytes);
    }
}
