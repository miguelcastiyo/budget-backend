# Passkey sign-in

## Why

Signing in on a phone means typing an email and password, or going through
Google. This happens on a new device, after sign-out, and when a session
reaches its 90-day cap. A passkey replaces all of that with one Face ID or
Touch ID prompt. Passkeys sync through iCloud Keychain (or Google Password
Manager), so one added on an iPhone also works on the user's Mac and iPad.

## What a passkey is, and is not

- A passkey **signs a person in**. It creates the same session as password
  sign-in.
- It **does not unlock the Vault**. After passkey sign-in the client still
  unlocks with Quick Unlock, the passphrase, or the Recovery Code, as today.
  Unlock grace still applies.
- Passkeys are an **add-on**:
  - They are not listed in `GET /me/auth-methods` and are not an
    `AuthMethodType`.
  - They never count toward the "last sign-in method" rule, so every account
    keeps a password or Google.
  - Password reset stays the way back in.

## Security model

- The server stores each passkey's public key, signature counter, backup
  flags, label, and a random 32-byte WebAuthn user handle. The handle is not
  derived from the user id or email, and every passkey of one user shares it.
  The private key never leaves the authenticator.
- Registration requires a resident (discoverable) key and user verification.
  Attestation is `none`, and any authenticator type works: a platform
  authenticator, a phone over hybrid, or a security key.
- Every ceremony uses a random, single-use challenge (`challenge_id`). A
  failed attempt also uses up its challenge.
- Registration, removal and re-authentication challenges are bound to the
  session that requested them.
- Sign-in challenges belong to no user until the passkey answers.
- Sign-in checks:
  - the origin is listed in `WEBAUTHN_ALLOWED_ORIGINS`
  - the RP ID hash
  - user verification
  - the signature
  - the signature counter, which catches cloned authenticators
  - that the returned user handle matches the stored one
  - that the account is active
- Registration, removal and listing are session-only. Registration and
  removal also need recent authentication (the same 15-minute window as other
  security changes).

## API

All routes are under `/api/v1`. Cookie-session writes need `X-CSRF-Token` as
usual. Options responses are the WebAuthn options in JSON form, with binary
fields as Base64URL without padding, plus `challenge_id`. This is the same
shape Quick Unlock uses, so the same Base64URL ↔ `ArrayBuffer` helpers work.

| Call | Auth | Result |
|---|---|---|
| `POST /auth/passkeys/options` | none | `200` request options, empty `allowCredentials`, `userVerification: "required"`, `timeout` 300000 ms |
| `POST /auth/sessions/passkey` `{challenge_id, credential, client_type?}` | none | `200` same body and cookie/token as `POST /auth/sessions/password` |
| `GET /me/passkeys` | session | `200 {passkeys: [{passkey_id, name, created_at, last_used_at, synced}], max_passkeys: 10}` |
| `POST /me/passkeys/registration/options` | session + recent auth | `200` creation options with existing passkeys in `excludeCredentials` |
| `POST /me/passkeys/registration/complete` `{challenge_id, credential, name?}` | session + recent auth | `201` passkey |
| `DELETE /me/passkeys/{passkey_id}` | session + recent auth | `204` |
| `POST /me/passkeys/reauth/options` | session | `200` request options limited to this user's passkeys |
| `POST /auth/sessions/reauth` `{method: "passkey", challenge_id, credential}` | session | `200 {status: "reauthenticated"}` |

`credential` is the `PublicKeyCredential` as JSON: `credential.toJSON()`
where supported, otherwise
`{id, rawId, type, response: {clientDataJSON, attestationObject | authenticatorData, signature, userHandle, transports}}`
with every binary value Base64URL-encoded.

### Errors

| Code | When | Suggested UI |
|---|---|---|
| `401 PASSKEY_NOT_RECOGNIZED` | The server doesn't know this credential. Usually the user picked the **Quick Unlock** credential, or a passkey they removed. | "That passkey isn't set up for signing in. Sign in with your password, then add a passkey in Settings." |
| `401 UNAUTHENTICATED` | Any other sign-in failure: expired or used challenge, bad signature, account inactive. | Generic "Couldn't sign in with that passkey"; fetch new options before retrying |
| `422 WEBAUTHN_CHALLENGE_INVALID` | Registration challenge expired or used | Restart registration |
| `422 WEBAUTHN_VERIFICATION_FAILED` | Registration response failed verification | Generic error |
| `409 PASSKEY_ALREADY_REGISTERED` | This authenticator already holds a passkey for the account | "This device already has a passkey" |
| `409 PASSKEY_LIMIT_REACHED` | 10 passkeys already | Ask the user to remove one |
| `409 PASSKEY_NOT_REGISTERED` | Re-authentication options requested with no passkeys | Offer password/Google re-authentication instead |
| `403 RECENT_AUTH_REQUIRED` | Registration or removal on a stale session | Re-authenticate, then retry |
| `429 RATE_LIMITED` | Too many attempts; `Retry-After` header present | Show the wait |

## Client protocol

### Sign in (sign-in page)

1. **Passkey autofill** (recommended, iOS 16+ / Safari 16+):
   - Give the email field `autocomplete="username webauthn"`.
   - On page load, if `PublicKeyCredential.isConditionalMediationAvailable?.()`
     resolves true:
     1. Call `POST /auth/passkeys/options`.
     2. Call `navigator.credentials.get({ publicKey: options, mediation: "conditional", signal })`.
     3. When it resolves, call `POST /auth/sessions/passkey` with
        `{challenge_id, credential, client_type: "web"}`.
   - iOS then offers the passkey in the keyboard's QuickType bar when the user
     taps the email field.
   - Abort the pending request (`AbortController`) before starting any other
     WebAuthn call, such as the button below.
   - The challenge lasts 5 minutes. If the request is still pending after
     about 4.5 minutes, abort it and start again with fresh options.
2. **"Sign in with a passkey" button**: the same flow without `mediation`. This
   is the modal sheet.
3. On `200`, handle the response exactly like password sign-in. Then continue
   to the usual Vault unlock.

### Add a passkey (Settings → Sign-in & security)

1. Show the section only when `window.PublicKeyCredential` exists. Show
   `GET /me/passkeys` as a list: name, "Synced" badge when `synced`, last used.
2. "Add a passkey":
   1. Call `POST /me/passkeys/registration/options`.
   2. On `403 RECENT_AUTH_REQUIRED`, run the existing re-authentication flow
      first.
   3. Call `navigator.credentials.create({ publicKey: options })`.
   4. Call `POST /me/passkeys/registration/complete` with
      `{challenge_id, credential, name}`. Suggest a name from the platform,
      for example "iPhone"; it is optional.
3. Treat `InvalidStateError` from `create()` as "this device already has a
   passkey" (`excludeCredentials` matched).
4. "Remove": call `DELETE /me/passkeys/{passkey_id}`. It needs recent
   authentication, the same as above.
5. A good moment to offer it: right after a successful password sign-in on a
   phone that has no passkey yet. Ask "Sign in with Face ID next time?" and
   follow the add flow. The session is fresh, so recent auth passes.

### Re-authenticate with a passkey

Where the app asks for the password to confirm a sensitive change, users with
a passkey can confirm with Face ID instead:

1. Call `POST /me/passkeys/reauth/options`. `409 PASSKEY_NOT_REGISTERED` means
   the user has no passkey, so fall back to password or Google.
2. Call `navigator.credentials.get({ publicKey: options })`.
3. Call `POST /auth/sessions/reauth` with
   `{method: "passkey", challenge_id, credential}`.

Frontend type changes: add
`{ method: "passkey"; challenge_id: string; credential: unknown }` to the reauth
request union. Leave `AuthMethodType` as `"password" | "google"`.

## Quick Unlock and passkeys in the iOS picker

Quick Unlock also creates a discoverable credential for the same site, so the
iOS passkey sheet can list two "Budget" entries:

- the **passkey** is labelled with the user's **email**
- the Quick Unlock credential is labelled with the **display name**

Choosing the Quick Unlock one at sign-in returns `401 PASSKEY_NOT_RECOGNIZED`.
Show the message from the error table. Consider naming this in the "Add a
passkey" UI ("appears as your email address").

## Configuration

Passkeys use the existing `WEBAUTHN_RP_ID`, `WEBAUTHN_RP_NAME` and
`WEBAUTHN_ALLOWED_ORIGINS`, and fail closed in production like Quick Unlock.
They add:

```bash
PASSKEY_SIGNIN_CHALLENGE_TTL_SECONDS=300   # 1-600
RATE_LIMIT_PASSKEY_OPTIONS_MAX=30          # per client IP
RATE_LIMIT_PASSKEY_OPTIONS_WINDOW_SECONDS=60
RATE_LIMIT_PASSKEY_CHANGE_MAX=20           # per session
RATE_LIMIT_PASSKEY_CHANGE_WINDOW_SECONDS=600
```

`POST /auth/sessions/passkey` shares the `RATE_LIMIT_AUTH_*` sign-in limit.
All of these limits key on the client IP. They only see real client IPs when
the frontend proxy sends the trusted-proxy headers (`TRUSTED_PROXY_SECRET`).
