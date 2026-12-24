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
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialDescriptor;
use Webauthn\PublicKeyCredentialParameters;
use Webauthn\PublicKeyCredentialRequestOptions;
use Webauthn\PublicKeyCredentialRpEntity;
use Webauthn\PublicKeyCredentialUserEntity;

final class QuickUnlockService
{
    private const PROFILE = 1;
    private const PURPOSE_REG = 'quick_unlock_registration';
    private const PURPOSE_ASSERT = 'quick_unlock_assertion';

    private readonly WebAuthnRelyingParty $relyingParty;

    public function __construct(
        private readonly PDO $pdo,
        private readonly Config $config,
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
        $this->interactive($auth); $this->states->requireEncryptedAuthority($auth->userId()); $this->vaultRequired($auth->userId()); $this->recentAuth->requireRecentInteractiveSession($auth);
        $input = $this->binary($request->input('prf_input'), 'prf_input', 32, 32);
        $challenge = random_bytes(32); $rpId = $this->rpId();
        $rp = PublicKeyCredentialRpEntity::create($this->config->get('WEBAUTHN_RP_NAME', 'Budget') ?? 'Budget', $rpId);
        $displayName = trim((string) ($auth->user['display_name'] ?? ''));
        if ($displayName === '') {
            $displayName = trim((string) ($auth->user['email'] ?? '')) ?: 'Budget user';
        }
        $user = PublicKeyCredentialUserEntity::create($displayName, self::userHandle($auth->userId(), (string) ($auth->deviceId ?: $auth->sessionId)), $displayName);
        $extension = AuthenticationExtensions::create([PseudoRandomFunctionInputExtensionBuilder::create()->withInputs($input)->build()]);
        $options = PublicKeyCredentialCreationOptions::create($rp, $user, $challenge, [PublicKeyCredentialParameters::createPk(-7), PublicKeyCredentialParameters::createPk(-257)], AuthenticatorSelectionCriteria::create('platform', 'required', 'required'), PublicKeyCredentialCreationOptions::ATTESTATION_CONVEYANCE_PREFERENCE_NONE, [], 60000, $extension);
        return $this->saveOptions($auth, self::PURPOSE_REG, null, $challenge, $options, ['prf_input'=>$this->b64($input)]);
    }

    public function registrationComplete(AuthContext $auth, Request $request, array $payload): array
    {
        $this->interactive($auth); $this->states->requireEncryptedAuthority($auth->userId()); $this->vaultRequired($auth->userId()); $this->recentAuth->requireRecentInteractiveSession($auth);
        $challenge = $this->consume($auth, $payload, self::PURPOSE_REG); $options = $this->deserialize($challenge['options_json'], PublicKeyCredentialCreationOptions::class); $credential = $this->credential($payload);
        try { if (!$credential->response instanceof AuthenticatorAttestationResponse) throw new \RuntimeException('Invalid attestation response'); $factory=$this->ceremonyFactory(); $record=AuthenticatorAttestationResponseValidator::create($factory->creationCeremony())->check($credential->response,$options,$this->rpId()); }
        catch (Throwable) { throw new HttpException(422,'WEBAUTHN_VERIFICATION_FAILED','WebAuthn verification failed'); }
        $wrapped = isset($payload['wrapped_vault_key']) ? $this->wrappedKey($payload['wrapped_vault_key']) : null;
        $status = $wrapped === null ? 'pending' : 'active'; $quickId=Str::randomId('quick');
        $recordJson = $this->serialize($record);
        $prfInput = $this->binary($payload['prf_input'] ?? null, 'prf_input', 32, 32);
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

    public function assertionOptions(AuthContext $auth, Request $request): array
    {
        $this->interactive($auth); $this->states->requireEncryptedAuthority($auth->userId()); $this->vaultRequired($auth->userId()); $rows=$this->repository->activeForDevice($auth->userId(),(string)($auth->deviceId ?: $auth->sessionId)); if ($rows===[]) throw new HttpException(404,'QUICK_UNLOCK_NOT_ENROLLED','Quick Unlock is not enrolled on this device');
        $challenge=random_bytes(32); $builder=PseudoRandomFunctionInputExtensionBuilder::create(); $allow=[]; foreach($rows as $row){$id=(string)$row['credential_id'];$record=$this->deserialize((string)$row['credential_record'],\Webauthn\CredentialRecord::class);$allow[]=$record->getPublicKeyCredentialDescriptor();$builder->withCredentialInputs($this->b64($id),(string)$row['prf_input']);}
        $options=PublicKeyCredentialRequestOptions::create($challenge,$this->rpId(),$allow,'required',60000,AuthenticationExtensions::create([$builder->build()]));
        return $this->saveOptions($auth,self::PURPOSE_ASSERT,null,$challenge,$options,[]);
    }

    public function status(AuthContext $auth): array
    {
        $this->interactive($auth);
        $this->states->requireEncryptedAuthority($auth->userId());
        $this->vaultRequired($auth->userId());
        $rows = $this->repository->activeForDevice($auth->userId(), (string) ($auth->deviceId ?: $auth->sessionId));
        foreach ($rows as $row) {
            if ($row['status'] === 'active') {
                return ['status' => 'enrolled', 'quick_unlock_id' => (string) $row['quick_unlock_id'], 'profile_version' => self::PROFILE];
            }
        }
        return ['status' => 'not_enrolled', 'quick_unlock_id' => null, 'profile_version' => self::PROFILE];
    }

    public function assertionComplete(AuthContext $auth, Request $request, array $payload): array
    {
        $this->interactive($auth);
        $userId = $auth->userId();
        $this->states->requireEncryptedAuthority($userId);
        $this->vaultRequired($userId);
        // Consume outside the transaction so a failed assertion cannot reuse its challenge.
        $challenge = $this->consume($auth, $payload, self::PURPOSE_ASSERT);
        $credential = $this->credential($payload);
        $options = $this->deserialize($challenge['options_json'], PublicKeyCredentialRequestOptions::class);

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
                $record = $this->deserialize($row['credential_record'], \Webauthn\CredentialRecord::class);
                $updated = AuthenticatorAssertionResponseValidator::create($this->ceremonyFactory()->requestCeremony())
                    ->check($record, $credential->response, $options, $this->rpId(), $credential->response->userHandle);
            } catch (Throwable) {
                throw new HttpException(422, 'WEBAUTHN_VERIFICATION_FAILED', 'WebAuthn verification failed');
            }

            $id = (string) $row['quick_unlock_id'];
            $updatedJson = $this->serialize($updated);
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
                'prf_input' => $this->b64((string) $row['prf_input']),
                'wrapped_vault_key' => $this->b64($wrapped),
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
        try {
            $this->audit->record($httpRequest, $auth->userId(), $auth->authType, 'quick_unlock.revoked', $targetType, $targetId, ['profile_version' => self::PROFILE]);
        } catch (Throwable) {
            // The revocation is already committed.
        }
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
    private function vaultRequired(int $userId): void { if($this->vaults->findByUser($userId)===null)throw new HttpException(409,'QUICK_UNLOCK_VAULT_REQUIRED','Initialize the Vault before enrolling Quick Unlock'); }
    // Relying-party configuration and parsing live in App\Security\WebAuthnRelyingParty (shared with passkeys).
    private function rpId(): string { return $this->relyingParty->rpId(); }
    private function ceremonyFactory(): CeremonyStepManagerFactory { return $this->relyingParty->ceremonyFactory(); }
    private function serialize(object $value): string { return $this->relyingParty->serialize($value); }
    private function deserialize(string $json,string $class): object { return $this->relyingParty->deserialize($json,$class); }
    private function credential(array $payload): PublicKeyCredential { return $this->relyingParty->credential($payload); }
    private function saveOptions(AuthContext $auth,string $purpose,?string $quickId,string $challenge,object $options,array $meta): array { $json=$this->serialize($options);$ttl=$this->relyingParty->challengeTtl();$id=$this->repository->createChallenge($auth->userId(),(string)$auth->sessionId,$purpose,$quickId,$challenge,$json,gmdate('Y-m-d H:i:s',time()+$ttl));$out=json_decode($json,true,512,JSON_THROW_ON_ERROR);$out['challenge_id']=$id;return$out; }
    private function consume(AuthContext $auth,array $payload,string $purpose): array { $id=(int)($payload['challenge_id']??0);$r=$this->repository->consumeChallenge($id,$auth->userId(),(string)$auth->sessionId,$purpose);if($r===null)throw new HttpException(422,'WEBAUTHN_CHALLENGE_INVALID','WebAuthn challenge is invalid or expired');return$r; }
    private function binary(mixed $value,string $field,int $min,int $max): string { return WebAuthnRelyingParty::binary($value,$field,$min,$max); }
    private function wrappedKey(mixed $value): string
    {
        $bytes = VaultCryptoProfile::WRAPPED_KEY_BYTES;
        return $this->binary($value, 'wrapped_vault_key', $bytes, $bytes);
    }
    private function b64(string $v): string { return WebAuthnRelyingParty::b64($v); }
}
