# Vault unlock grace

## Why

The usable Vault key lives only in page memory. iOS frequently discards
backgrounded home-screen web apps, so returning to Budget reloads the page and
asks for Quick Unlock again even after a few seconds away. Unlock grace lets the
client reopen the Vault after such a reload, without Quick Unlock, if the user
was away for less than the idle timeout (default 10 minutes) and the last real
unlock was less than the maximum age ago (default 12 hours).

## Security model

Unlock grace is a split key.

- The server issues a random 32-byte `grace_key` bound to one session.
- The client wraps its Vault key with `grace_key` (AES-KW), stores only the
  wrapped copy on the device, and discards `grace_key`.
- To reopen, the client asks the server for `grace_key` again. The server
  answers only for the same session, while that session is live, within the
  idle timeout of the last create/redeem/activity call, and within the maximum
  age. It decides validity with its own clock.

The server never receives the wrapped Vault key, and the device never stores
`grace_key`. Neither half alone recovers the Vault key. Sign-out, device
removal, password reset, account deletion, session expiry, "Lock now", and Vault
passphrase or recovery replacement all end the grace.

Trade-off: within the window, someone holding the unlocked, signed-in device
can reopen the Vault without Quick Unlock. That is the same exposure as the
page still being in memory.

## API

All routes are session-only, under `/api/v1`, and cookie-session writes need
`X-CSRF-Token` as usual.

| Call | Result |
|---|---|
| `POST /me/vault/unlock-grace` | `201 {grace_id, grace_key, idle_timeout_seconds, expires_at}`. Replaces any earlier grace for this session. |
| `POST /me/vault/unlock-grace/{grace_id}/redeem` | `200`, same body. Restarts the idle timeout. |
| `POST /me/vault/unlock-grace/{grace_id}/activity` | `204`. Restarts the idle timeout. |
| `DELETE /me/vault/unlock-grace` | `204`, idempotent. |

`grace_key` is Base64URL without padding (32 bytes). Every failure of redeem or
activity is `404 UNLOCK_GRACE_UNAVAILABLE`. The client cannot and need not tell
why. The same error from create means the feature is disabled on this server.

## Client protocol

1. **After any successful unlock** (passphrase, Recovery Code, or Quick Unlock):
   - Call `POST /me/vault/unlock-grace`.
   - Import `grace_key` as a non-extractable AES-KW key with usages
     `["wrapKey", "unwrapKey"]`.
   - Wrap the Vault key with `crypto.subtle.wrapKey("raw", vaultKey, graceKey, "AES-KW")`.
     This needs an *extractable* copy of the Vault key for that one call:
     - The passphrase and recovery paths already produce one
       (`quickUnlockWrapKey` in `lib/privacy/vault-crypto.ts`).
     - The Quick Unlock path currently unwraps a non-extractable key
       (`lib/privacy/quick-unlock.ts`). It must also unwrap an extractable copy
       for wrapping, then drop it.
     - Never keep the extractable copy beyond the wrap call.
   - Store `{account_id, vault_id, grace_id, wrapped_vault_key}` in IndexedDB.
     Never store `grace_key`.

2. **On page load, before showing the lock screen:**
   - If IndexedDB holds a grace for this account, call
     `POST /me/vault/unlock-grace/{grace_id}/redeem`.
   - On `200`, unwrap with `crypto.subtle.unwrapKey("raw", wrapped, graceKey, "AES-KW", vaultKeyAlgorithm, false, ["encrypt", "decrypt"])`,
     install it with `VaultManager.installRuntimeKey`, and bootstrap as usual.
   - On `404`, a decrypt failure, or any other error, delete the IndexedDB entry
     and show the normal lock screen.

3. **While the page is visible:**
   - Call `POST /me/vault/unlock-grace/{grace_id}/activity` about every 60
     seconds, and on `visibilitychange` to `visible`.
   - Do not send activity while hidden. iOS suspends timers in the background,
     which is what makes the idle timeout measure time away.
   - On `404`, delete the IndexedDB entry. The vault stays unlocked in memory
     until the page goes away.

4. **On Lock, sign-out, account switch, or a Vault passphrase change:**
   - Delete the IndexedDB entry.
   - For an explicit Lock, also call `DELETE /me/vault/unlock-grace`.

## Configuration

| Variable | Default | Meaning |
|---|---|---|
| `VAULT_UNLOCK_GRACE_IDLE_SECONDS` | `600` | Idle timeout. `0` disables the feature. |
| `VAULT_UNLOCK_GRACE_MAX_HOURS` | `12` | Maximum age after the last real unlock. |
| `RATE_LIMIT_UNLOCK_GRACE_MAX` / `_WINDOW_SECONDS` | `30` / `600` | Limit on create and redeem per session. |
