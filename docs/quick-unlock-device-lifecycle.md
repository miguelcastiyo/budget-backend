# Quick Unlock device lifecycle

Budget uses one opaque client-generated `device_id` across the authenticated
sessions created by that device. The identifier is not a fingerprint and does
not contain hardware, location, or credential-manager data. Existing sessions
are assigned a fresh opaque identity during the migration; existing Quick
Unlock records are associated with that identity where their prior session
association is known. The web proxy forwards `X-Budget-Device-ID` at sign-in.
Sessions created without a valid device hint receive a new ID, so earlier
entries may still appear separately. Quick Unlock stays associated with the
device ID under which it was enrolled.

The lifecycle semantics are deliberately distinct:

- Sign out revokes the current session only. It does not remove the Budget
  device or disable its Quick Unlock authorization.
- Disable Quick Unlock revokes all active and pending credentials for the
  current device while leaving its sessions active. It is safe to retry.
- A successful replacement retires other credentials for the same device in the
  transaction that saves or activates the replacement. Until activation, a
  pending replacement leaves the existing active credential authorized.
- Remove Device revokes all sessions and active or pending Quick Unlock
  credentials for the device in one transaction. Repeating the removal is
  idempotent while a session or credential row still identifies the device.

Session retention leaves Quick Unlock enrollment in place. When the last
session is pruned, Settings shows the enrollment under Other devices with a
generic device name and a signed-out status. Users can remove it from there.
Unfinished enrollments appear as Quick Unlock setup incomplete and can also be
removed. These entries do not count toward the signed-in device total.

Device removal requires a session-only request, recent authentication, and the
existing cookie-session CSRF protection. The device response exposes only
coarse display metadata and `enabled`, `pending`, or `not_enabled` Quick Unlock
status. It never exposes credential IDs, public key
material, PRF input, wrapper bytes, or Vault material.

Deploy the backend's `DELETE /api/v1/me/vault/quick-unlock` route before the
Settings client that uses device-wide Disable.

Removing a device revokes Budget authorization, not an external Apple,
iCloud, browser, or credential-manager passkey. A credential that remains
available elsewhere cannot retrieve the removed device's wrapper because
assertion completion is still bound to the active Budget device authorization.
Completion checks the current account, session, and credential in the same
transaction that records the assertion. A challenge from an earlier session
state cannot authorize an unlock after the session or credential is revoked.
An offline browser may retain already-decrypted runtime memory until it next
contacts the service; the backend makes no remote RAM-erasure claim.
