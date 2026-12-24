# Budget API v1 Contract (Session-Based)

This guide describes the PHP backend. The [OpenAPI specification](openapi.yaml) is the public route and schema reference.

## 1) API Conventions
- Base path: `/api/v1`
- API request and response bodies use `application/json`.
- Timestamps are UTC. Formats are specified by each endpoint.

### Health Endpoints

`GET /health`

Purpose:
- Liveness check for the PHP API process.
- Does not require authentication.
- Does not open a database connection.

Response `200`:
```json
{
  "ok": true,
  "service": "budget-api",
  "check": "health",
  "time": "2026-05-04T12:00:00+00:00"
}
```

`GET /ready`

Purpose:
- Readiness check for dependencies required to serve normal API traffic.
- Does not require authentication.
- Checks MariaDB by opening a connection and running `SELECT 1`.

Response `200` when ready:
```json
{
  "ok": true,
  "service": "budget-api",
  "check": "ready",
  "dependencies": {
    "database": "ok"
  },
  "time": "2026-05-04T12:00:00+00:00"
}
```

Response `503` when not ready:
```json
{
  "ok": false,
  "service": "budget-api",
  "check": "ready",
  "dependencies": {
    "database": "error"
  },
  "time": "2026-05-04T12:00:00+00:00"
}
```

The frontend also proxies these as `/api/v1/health` and `/api/v1/ready` from the frontend domain.

### Fixed Category Enum
- `needs`
- `wants`
- `savings`

Categories are fixed in v1 (not user-editable). Debt payments use `needs` plus a normal user-managed `Debt` tag.

## 2) Authentication & Session Model

### Financial Privacy Status

`GET /api/v1/me/privacy` returns the authenticated user's control-plane status:

```json
{
  "financial_privacy_state": "vault_setup_required"
}
```

The endpoint is read-only and does not expose financial data, secrets, ciphertext, backup details, or failure messages. Migration start/cutover routes are not implemented in Phase 1 and must not be inferred from this endpoint.

### Client-owned Vault foundation

`GET /api/v1/me/vault` and `POST /api/v1/me/vault` are session-only routes. Initialization requires recent interactive authentication and a CSRF token for cookie sessions. The browser creates a random AES-GCM-256 Vault key, wraps it with a PBKDF2-HMAC-SHA-256-derived AES-KW key and a separate random recovery AES-KW key, then sends only the opaque wrapped materials. This endpoint receives wrapped keys only. Encrypted financial payloads go through the encrypted-record endpoints.

New accounts begin in `vault_setup_required`. After Recovery Code confirmation, the client sends the opaque wrappers and the backend atomically initializes encrypted authority and transitions the account to `encrypted`. Exact repeated initialization is idempotent, while a different second payload returns `VAULT_ALREADY_INITIALIZED`.

### Encrypted record substrate

The session-authenticated endpoints include `POST /api/v1/me/encrypted-records`, `GET/PUT/DELETE /api/v1/me/encrypted-records/{record_id}`, and `GET /api/v1/me/encrypted-records/sync`. Use `POST /api/v1/me/encrypted-records/batch` for atomic structural create/update/tombstone persistence with expected revisions and batch idempotency. These endpoints persist opaque client-encrypted envelopes only; they do not interpret financial semantics.

Record envelope versions and revisions must be whole numbers. Invalid metadata
returns `422` and rolls back any other writes in the same batch.

The visible envelope metadata is limited to the opaque `vault_id` and `record_id`, envelope version `1`, record revision, Base64URL AES-GCM IV/ciphertext, deletion state, and a per-user monotonic sync sequence. The backend never decrypts, searches, validates, logs, or interprets financial meaning. Ciphertext is stored as binary with a 262,144-byte maximum and may reveal approximate plaintext size.

`record_id` is case-sensitive. Use its original spelling in encrypted envelopes and URL-encode it once when sending it as a path segment. For example, the stored record ID `mig:transaction:123` can be addressed as `mig%3Atransaction%3A123`.

Updates require `expected_revision` and an envelope revision exactly one higher. Single and batch writes use the same per-record conflict rules. A stale update or delete returns `ENCRYPTED_RECORD_REVISION_CONFLICT` with `current_revision` in the error details. A nonmatching write against a deleted record returns `ENCRYPTED_RECORD_TOMBSTONED`. Exact per-record retries return the recorded result without advancing its revision or sync sequence. Deletes retain sync-visible tombstones, and record IDs are never reusable. Sync uses `after` plus bounded cursor pagination and is compacted: each record changed after the cursor is returned once at its latest revision. Omitted/zero `after` returns a snapshot of live records for a client starting from empty state (tombstones omitted from that first page); clients must replace, not merge, local state when syncing from `0`. On the final page `next_cursor` advances to the account's current sequence.

Batch idempotency keys are case-sensitive. Send `creates`, `updates`, and `tombstones` as JSON arrays, using `[]` for any empty list. Retry a batch with the same `idempotency_key` and the original payload, including the original encrypted envelopes, per-record mutation keys, and mutation order. While the replay row is retained, a matching retry returns its stored records with `idempotent: true`. A different payload for the same key returns HTTP 409 with `ENCRYPTED_BATCH_IDEMPOTENCY_CONFLICT`. Stored results from before request fingerprinting return the same conflict because the original request cannot be verified. After either conflict, sync to check the current state before submitting a new batch.

### Goals
- Invite-only access, no public sign-up.
- Support Google and email/password.
- Session-based auth for web now and iOS later with minimal backend change.

### Session Transport
- Web: secure, httpOnly cookie `sid`.
- Native (future iOS): `Authorization: Session <session_token>`.
- Both map to the same `user_sessions` table (single session domain model).
- API testing: sign in normally and use the resulting session cookie or `Authorization: Session <session_token>` header.

### Recent authentication

Normal login establishes a Budget session. Sensitive operations also require
short-lived proof for that same session. Password and passkey sign-in issue
proof immediately. The browser sends the HttpOnly `sid_recent` cookie
automatically. Native clients keep `session.recent_auth_token` from sign-in
or the top-level `recent_auth_token` from reauthentication in secure storage
and send it as `X-Recent-Auth-Token` alongside the session token.
A successful `POST /auth/sessions/reauth` replaces the previous proof without
changing the session ID or device association. A session with insufficient
proof returns `403 RECENT_AUTH_REQUIRED` for guarded operations.

Use `POST /auth/sessions/google/options` before Google sign-in or invitation
acceptance to obtain a five-minute `challenge_id`, `nonce`, and `expires_at`.
For Google reauthentication, obtain the challenge from the authenticated
`POST /auth/sessions/reauth/google/options` endpoint instead. Pass the nonce to
Google Identity Services, then submit the challenge ID with the Google ID token.

Google recency is judged by the challenge, not by the token's `auth_time`.
Google sets `auth_time` to the user's last Google Account sign-in on the device,
which is often weeks old, and offers no way to force a fresh one. A Google token
counts as recent authentication when its challenge is unexpired, unused, bound
to the same session (or, for sign-in, to no session), and matches the token's
`nonce`, and when the token's `iat` is no earlier than the challenge's creation
(within `GOOGLE_ID_TOKEN_CLOCK_SKEW_SECONDS`). The proof then lasts
`RECENT_AUTH_WINDOW_SECONDS` from verification. Each challenge can be used once.

Google sign-in without a challenge, or with a token whose `iat` predates its
challenge, still establishes an ordinary session without proof. Google
reauthentication with a missing, expired, reused, or mismatched challenge, or
with such a token, returns `403 GOOGLE_REAUTH_REQUIRED`; request a new challenge
and retry.
An invalid reauthentication credential returns `401 REAUTH_VERIFICATION_FAILED`.
Clients should keep the underlying session for that credential error and
keep the pending action available while the user retries.

Browser requests that issue a session must use JSON and an Origin from
`SESSION_WEB_ALLOWED_ORIGINS`. Native sign-in returns credentials in JSON.
Responses with authentication credentials or challenges use
`Cache-Control: no-store`.

### CSRF
- Cookie sessions require `X-CSRF-Token` on non-GET requests.
- The stable CSRF token is returned as `session.csrf_token` on sign-in and as `csrf_token` by `GET /auth/sessions/current`. Retrieve it again after reload when it is missing. Multiple tabs can use the same token.
- Missing/invalid CSRF token for cookie-session writes returns `403 FORBIDDEN`.
- CSRF is not required for `Authorization: Session <session_token>` requests; cookie-session writes require `X-CSRF-Token`.

### Session Object
```json
{
  "session_id": "ses_01J...",
  "expires_at": "2026-03-12 18:33:21",
  "csrf_token": "..."
}
```

## 3) Invite-Only Onboarding

Frontend requirement:
- Invite links must enter an invite-acceptance flow, not a plain sign-in form.
- If the frontend receives an `invite_token`, it must preserve that token through the acceptance flow and keep the user in invite mode until account creation succeeds or the invite is rejected as invalid/expired.
- The acceptance UI must present two explicit choices when appropriate:
- `Continue with Google` -> `POST /auth/invitations/accept-google`
- `Set password` -> `POST /auth/invitations/accept-password`
- New invitees must not be asked to sign in with an existing password before they have completed password setup.
- The password acceptance form should prefill and lock the invited email, collect `display_name`, `password`, and `client_type`, and clearly communicate that submitting the form creates the account and signs the user in.
- The invite acceptance experience should reuse the main auth screen's visual language and be optimized for narrow mobile viewports and iOS installed-web-app behavior.

### 3.1 Create Invite
`POST /auth/invitations`

Auth required: inviter must be owner.

Request:
```json
{
  "invitee_name": "New User",
  "email": "newuser@example.com",
  "role": "member",
  "expires_at": "2026-03-12T00:00:00Z",
  "email_subject": "You are invited to Budget App",
  "email_body": "I sent you an invite to join Budget."
}
```

Response `201`:
```json
{
  "invite_id": "inv_123",
  "invitee_name": "New User",
  "email": "newuser@example.com",
  "role": "member",
  "status": "pending",
  "expires_at": "2026-03-12T00:00:00Z",
  "created_at": "2026-03-05T00:00:00Z",
  "accepted_at": null
}
```

### 3.1.1 List Invites
`GET /auth/invitations`

Auth required: user must be owner.

Revoked invites remain visible for account history and can no longer be accepted.

Response `200`:
```json
{
  "items": [
    {
      "invite_id": "inv_123",
      "invitee_name": "New User",
      "email": "newuser@example.com",
      "role": "member",
      "status": "pending",
      "expires_at": "2026-03-12T00:00:00Z",
      "created_at": "2026-03-05T00:00:00Z",
      "accepted_at": null
    }
  ]
}
```

### 3.1.2 Revoke Invite
`DELETE /auth/invitations/{invite_id}`

Auth required: user must be owner.

Behavior:
- Only pending, non-expired invites can be revoked.
- Revoked invites remain visible in list results with `status: "revoked"`.
- Revoked invite links stop working and follow the existing inactive invite failure path.

Response `204`:
- No body

Response `404`:
- Invite does not exist or is no longer revocable because it was already accepted, expired, or revoked.

### Deactivate an invited account

`DELETE /auth/invitations/{invite_id}/account` returns `204` after deactivating
the account and revoking its sessions. The owner must have issued the
accepted invitation. An absent or inactive invited account returns `404`.
This endpoint retains the account and its data.

### 3.1.3 Preview Invite Acceptance Path
`GET /auth/invitations/preview?invite_token=...`

Public route used by invite-acceptance clients before rendering the setup UI.

Frontend behavior:
- Call this route as soon as an invite link is opened.
- Use `preferred_auth_provider` as the initial branch selector for the invite screen.
- Classification rule is intentionally simple and centralized here:
- invited `gmail.com` / `googlemail.com` addresses return `preferred_auth_provider: "google"`
- every other address returns `preferred_auth_provider: "password"`
- Frontends may still offer the other branch as a secondary fallback, but should not mix both paths equally by default.

Response `200`:
```json
{
  "invite_id": "inv_123",
  "invitee_name": "New User",
  "email": "new.user@gmail.com",
  "preferred_auth_provider": "google"
}
```

### 3.2 Accept Invite with Email/Password
`POST /auth/invitations/accept-password`

Frontend behavior:
- This route is the required account-creation path for invited users who are not completing onboarding with Google.
- It is not a sign-in route and should be presented as password setup / account creation in the UI.
- Password rule (shared by invite acceptance, password reset confirm, and `POST`/`PATCH /me/auth-methods/password`): at least 8 characters and at most 72 bytes when UTF-8 encoded. Violations return `422 VALIDATION_ERROR` with a `password` field detail (`must be at least 8 characters` or `must be at most 72 bytes`). Sign-in does not apply the maximum.

Request:
```json
{
  "invite_token": "...",
  "display_name": "Miguel",
  "password": "StrongPassword123!"
}
```

Response `201`:
```json
{
  "user": {
    "id": "usr_123",
    "email": "newuser@example.com",
    "display_name": "Miguel",
    "avatar_url": null,
    "onboarding_complete": true,
    "user_preferences": {
      "appearance": {
        "theme": "system",
        "accent": "sage"
      },
      "onboarding": {
        "dismissed": false
      }
    }
  },
  "session": {
    "session_id": "ses_...",
    "expires_at": "2026-03-12T18:33:21Z",
    "csrf_token": "2c6d4f..."
  }
}
```

### 3.3 Accept Invite with Google
`POST /auth/invitations/accept-google`

Frontend behavior:
- When an invite token is present, Google continuation must use this invite-accept route rather than the normal Google sign-in route.
- The UI should preserve the same invite context and visual treatment used by the password acceptance branch.

Request:
```json
{
  "invite_token": "...",
  "google_id_token": "...",
  "display_name": "Miguel"
}
```

Rules:
- Google email must match invite email.
- A Google account already linked to another Budget account returns `409 CONFLICT`. The invite remains pending.
- When Google provides a profile picture, backend stores it in `users.avatar_url` and returns it as `avatar_url` in auth/profile responses.

Response `201`: same shape as password accept. The current sign-in method is
available through `GET /me/auth-methods`.
Both acceptance routes return `409 CONFLICT` if an account already exists for
the invited email. The conflicting request leaves the invite pending.

### 3.4 Sign In
`POST /auth/sessions/password`

Request:
```json
{
  "email": "newuser@example.com",
  "password": "StrongPassword123!",
  "client_type": "web"
}
```

`POST /auth/sessions/google`

Request:
```json
{
  "google_id_token": "...",
  "client_type": "web"
}
```

Sign-in requires an existing account or, for Google, a valid invitation supplied
as `invite_token` for the verified Google email. Prefer the invitation
acceptance endpoint for that flow. Browser responses set the session cookies.
Native responses include `session.session_token`. Both include
`session.csrf_token` and `user.user_preferences`.

### 3.5 Sign Out
`DELETE /auth/sessions/current`

Invalidates current session.

### 3.6 Request Password Reset
`POST /auth/password-reset/request`

Request:
```json
{
  "email": "newuser@example.com"
}
```

Response `202` is intentionally generic:
```json
{
  "status": "accepted",
  "message": "If a password account exists for that email, a reset link will be sent shortly."
}
```

Rules:
- Only active email/password accounts receive reset emails.
- Unknown emails and Google-only accounts receive the same generic response.
- `202` acknowledges the request. Delivery may complete later, and a newer
  request supersedes older links and queued sends.
- Reset tokens are hashed at rest and expire after `PASSWORD_RESET_TOKEN_TTL_MINUTES` (default `30`).

### 3.7 Confirm Password Reset
`POST /auth/password-reset/confirm`

Request:
```json
{
  "reset_token": "...",
  "password": "NewStrongPassword123!"
}
```

Response `200`:
```json
{
  "status": "completed",
  "message": "Password has been reset. Sign in with your new password."
}
```

Rules:
- Reset tokens are one-time use.
- New passwords must be at least 8 characters.
- Completing a reset revokes existing sessions for that user.
- Password reset request and completion events are audit logged.

## 4) Profile & Account

### 4.1 Get Profile
`GET /me`

Use `GET /me/auth-methods` for the current sign-in-method inventory, derived
from `auth_identities` and `password_credentials`.

Response:
```json
{
  "id": "usr_123",
  "email": "newuser@example.com",
  "display_name": "Miguel",
  "avatar_url": "https://lh3.googleusercontent.com/a/...",
  "email_verified": true,
  "created_at": "2026-03-05T18:33:21Z",
  "onboarding_complete": true,
  "user_preferences": {
    "appearance": {
      "theme": "system",
      "accent": "sage"
    },
    "onboarding": {
      "dismissed": false
    }
  }
}
```

### 4.1.1 Get Auth Methods
`GET /me/auth-methods`

Returns the authenticated account's read-only provider-neutral sign-in-method
inventory. It does not expose provider subjects, password hashes, or method
mutation controls.

```json
{
  "methods": [
    {
      "type": "google",
      "provider_email": "user@example.com",
      "connected_at": "2026-08-14T20:00:00Z",
      "last_used_at": "2026-08-14T20:15:00Z"
    }
  ]
}
```

### 4.2 Update Display Name
`PATCH /me`

Request:
```json
{
  "display_name": "Miguel Castillo"
}
```

### 4.3 Read User Preferences
Read `user_preferences` from `GET /me`.

Preference fields:
```json
{
  "appearance": {
    "theme": "dark",
    "accent": "ocean"
  },
  "onboarding": {
    "dismissed": false
  }
}
```

Notes:
- Preferences are stored at the account level on the `users` record.
- Unknown or invalid preference keys are rejected by the backend.
- Currently supported:
  - `appearance.theme`: light, dark or system display mode (`light | dark | system`)
  - `appearance.accent`: color theme, `sage | ocean | teal | plum | ink` (default `sage`)
  - `onboarding.dismissed`: `true | false`

### 4.4 Update User Preferences
`PATCH /me/preferences`

Request:
```json
{
  "appearance": {
    "accent": "ocean"
  }
}
```

Response `200`:
```json
{
  "appearance": {
    "theme": "dark",
    "accent": "ocean"
  },
  "onboarding": {
    "dismissed": false
  }
}
```

Notes:
- Updates are merged server-side into the existing preference document.
- The frontend uses this endpoint to save the display mode and color theme across sessions and devices.

### 4.5 Setup Status
`GET /me/setup-status`

Returns account onboarding preferences and compatibility fields. The client
derives financial setup progress from encrypted records.

Response `200`:
```json
{
  "budget_profile_complete": true,
  "has_transactions": true,
  "has_recurring_expenses": true,
  "has_imported_data": true,
  "first_transaction_added": true,
  "first_recurring_expense_added": true,
  "first_import_completed": true,
  "onboarding_dismissed": false,
  "recommended_next_action": "none"
}
```

### 4.6 Update Onboarding State
`PATCH /me/onboarding-state`

Request:
```json
{
  "onboarding_dismissed": true
}
```

Response `200`:
```json
{
  "onboarding_dismissed": true
}
```

### 4.7 Request Email Change (Password Users Only)
`POST /me/email-change/request`

Request:
```json
{
  "new_email": "new.address@example.com"
}
```

Rules:
- Allowed only when a password credential exists.
- Requires recent interactive authentication. A stale session returns `403 RECENT_AUTH_REQUIRED`.
- Sends a verification code to `new_email` after committing the pending request.
  The account email changes only after verification.
- A delivery failure returns `500 INTERNAL_ERROR` and cancels that request. The
  client can retry without invalidating earlier pending requests.
- Rate limited.

Response `202`:
```json
{
  "email_change_id": "emc_123",
  "status": "verification_pending"
}
```

### 4.8 Verify Email Change
`POST /me/email-change/verify`

Request:
```json
{
  "email_change_id": "emc_123",
  "verification_code": "123456"
}
```

Rules:
- Requires recent interactive authentication. A stale session returns `403 RECENT_AUTH_REQUIRED`.
- A successful confirmation changes the email, consumes the code, and cancels any other pending email-change requests and password-reset links in one transaction.
- Rate limited.

Response `200`:
```json
{
  "email": "new.address@example.com",
  "email_verified": true
}
```

### 4.9 Manage Sign-In Methods
`GET /me/auth-methods` is the authoritative inventory. A Budget account may have Google, password, or both methods.

Authenticated, recently reauthenticated sessions may use:

- `POST` / `DELETE /me/auth-methods/google`
- `POST` / `PATCH` / `DELETE /me/auth-methods/password`

Connecting Google verifies its provider subject and never auto-links or changes the Budget profile email. A method cannot be removed when it is the account's last usable method. Successful method changes keep the current session and revoke other sessions. Connecting an already linked Google identity returns the existing methods and keeps all sessions active. Adding, changing, or removing a password also cancels pending reset links.

Response `200` contains the updated `methods` array with the same shape as
`GET /me/auth-methods`.

### 4.10 List Audit Logs
`GET /me/audit-logs?limit=50`

Auth required: session auth only. User must be `owner` or `admin`.

Audit logs are written for security-sensitive account events:
- `invitation.created`
- `invitation.accepted`
- `profile.updated`
- `profile.preferences_updated`
- `profile.email_change_requested`
- `profile.email_changed`
- `profile.auth_provider_changed`
- `profile.password_reset_requested`
- `profile.password_reset_completed`

Historical audit rows may also contain `actor_auth_type: api_key` and the
legacy actions `master_api_key.created` or `master_api_key.revoked`. The
retired credential cannot create new events.

Response:
```json
{
  "items": [
    {
      "event_id": "aud_123",
      "actor_user_id": "1",
      "actor_email": "owner@example.com",
      "actor_auth_type": "session",
      "action": "profile.updated",
      "target_type": "user",
      "target_id": "1",
      "ip_address": "127.0.0.1",
      "user_agent": "Mozilla/5.0",
      "metadata": {"fields": ["display_name"]},
      "created_at": "2026-03-05 19:12:00"
    }
  ]
}
```

## 5) Financial data and CSV

The client owns budgets, transactions, taxonomy, reporting, and CSV import and
export. It syncs opaque encrypted envelopes through the encrypted-record API.
See [financial domain invariants](docs/financial-domain-invariants.md) for the
behavior contract and the [archived plaintext API](docs/archive/plaintext-financial-api.md)
for migration history.

## 6) Standard Errors

Error shape:
```json
{
  "error": {
    "code": "VALIDATION_ERROR",
    "message": "Request validation failed",
    "details": [
      { "field": "date", "message": "is required" }
    ]
  }
}
```

Common codes:
- `UNAUTHENTICATED` (`401`)
- `FORBIDDEN` (`403`)
- `NOT_FOUND` (`404`)
- `CONFLICT` (`409`)
- `VALIDATION_ERROR` (`422`)
- `RATE_LIMITED` (`429`)
- `INTERNAL_ERROR` (`500`)

## 7) Rate Limits

Rate limited endpoints return `429 RATE_LIMITED` with a `Retry-After` header
(seconds until the window resets). The error message names the wait, for
example `Too many attempts. Try again in 45 seconds.`, and `details` contains
`{"field": "retry_after_seconds", "message": "45"}`.

Client-address limits cover password, Google, and passkey sign-in,
reauthentication, Google and passkey challenge creation, invitation acceptance,
and password reset.

Per-session and client-address limits cover invite creation, device removal,
profile and preference edits, email-change requests, sign-in method changes,
passkey management, Quick Unlock, and unlock-grace creation and redemption.

Rate limit defaults are configured with `RATE_LIMIT_*` environment variables in `.env.example`.

## 8) Authorization Rules
- Account, Vault, and encrypted-record operations use the authenticated user’s scope.
- The audit log is an owner/admin view of recent backend events.
- Only owners can create/list invites.
- Only owner/admin can list audit logs.

## 9) Non-Goals (v1)
- Public self-signup
- Bank aggregation integrations
- Shared household budgets
- Native iOS-specific endpoints (same contract, different session transport)

# Quick Unlock and device endpoints

`PUT /api/v1/me/vault/passphrase` and `PUT /api/v1/me/vault/recovery` are
session-only, recent-auth-protected wrapper replacement operations. Vault setup
and replacement require each `wrapped_vault_key` to decode to exactly 40 bytes.
Invalid input returns `422 VAULT_PAYLOAD_INVALID` before Vault metadata changes.
Clients send opaque wrapper metadata and keep raw keys and secrets locally.

Quick Unlock is an optional device-scoped wrapper around the existing Vault
key. The following routes are session-only; registration options and
completion also require recent interactive authentication:

- `POST /api/v1/me/vault/quick-unlock/registration/options`
- `POST /api/v1/me/vault/quick-unlock/registration/complete`
- `POST /api/v1/me/vault/quick-unlock/assertion/options`
- `POST /api/v1/me/vault/quick-unlock/assertion/complete`
- `GET /api/v1/me/vault/quick-unlock`
- `DELETE /api/v1/me/vault/quick-unlock`
- `DELETE /api/v1/me/vault/quick-unlock/{quick_unlock_id}`

An enrollment replaces other credentials for the device when it becomes active.
A pending enrollment keeps the existing active credential authorized until then.
Device-wide Disable uses the authenticated session's device, requires recent
authentication and cookie-session CSRF proof, and returns `204` even when
Quick Unlock is already off. The credential-ID endpoint revokes one credential.

The server verifies WebAuthn ceremonies and stores only public credential
material, non-secret PRF input, device association, counters, and an opaque
wrapped Vault key. A Quick Unlock wrapper supplied for registration or pending
activation must decode to exactly 40 bytes. PRF output, the derived Quick Unlock
key, Vault key, passphrase, Recovery Code, and financial plaintext never cross
the API.

Assertion options send each credential's PRF input in
`extensions.prf.evalByCredential`, keyed by the same base64url credential ID as
its `allowCredentials` entry. The browser returns PRF output only for a key that
matches an allowed credential, so a mismatch makes Quick Unlock fail.

Registration uses the PRF input saved with its challenge. Completion may omit
the repeated `prf_input`. A supplied value must match the original input.

Vault unlock grace lets a client reopen its Vault after a page reload (iOS
discards backgrounded web apps) without repeating Quick Unlock, for a short
server-enforced window. It is a split key; see
[docs/unlock-grace.md](docs/unlock-grace.md) for the client protocol.

- `POST /api/v1/me/vault/unlock-grace` → `201 {grace_id, grace_key, idle_timeout_seconds, expires_at}`
- `POST /api/v1/me/vault/unlock-grace/{grace_id}/redeem` → `200`, same body
- `POST /api/v1/me/vault/unlock-grace/{grace_id}/activity` → `204`
- `DELETE /api/v1/me/vault/unlock-grace` → `204` (idempotent "Lock now")

A grace is valid only for the session that created it while that session is
live, within `VAULT_UNLOCK_GRACE_IDLE_SECONDS` (default 600) of the last
create/redeem/activity call, and within `VAULT_UNLOCK_GRACE_MAX_HOURS`
(default 12) of creation. Every failure is `404 UNLOCK_GRACE_UNAVAILABLE`.
Sign-out, device removal, password reset, account deletion, session expiry,
and Vault passphrase or recovery replacement end it. Responses carrying
`grace_key` are `Cache-Control: no-store`. The server never receives the
wrapped Vault key.

# Passkey sign-in

Passkeys are discoverable WebAuthn credentials that sign a user in with one
Face ID / Touch ID prompt. They are an **add-on**: they are not listed in
`/me/auth-methods` and never count toward the last-sign-in-method rule, so
every account keeps a password or Google. See
[docs/passkeys.md](docs/passkeys.md) for the client protocol.

- `POST /api/v1/auth/passkeys/options` (no auth) → `200` WebAuthn request
  options plus `challenge_id`; `allowCredentials` is empty (usernameless).
- `POST /api/v1/auth/sessions/passkey` `{challenge_id, credential, client_type?}`
  → `200`, the same body and cookie/token as password sign-in.
- `GET /api/v1/me/passkeys` → `200 {passkeys: [{passkey_id, name, created_at, last_used_at, synced}], max_passkeys}`
- `POST /api/v1/me/passkeys/registration/options` (recent auth) → `200`
  creation options plus `challenge_id`.
- `POST /api/v1/me/passkeys/registration/complete` (recent auth)
  `{challenge_id, credential, name?}` → `201` passkey.
- `DELETE /api/v1/me/passkeys/{passkey_id}` (recent auth) → `204`.
- `POST /api/v1/me/passkeys/reauth/options` → `200` request options limited to
  the user's passkeys; complete with `POST /api/v1/auth/sessions/reauth`
  `{method: "passkey", challenge_id, credential}`.

Challenges are single use. Sign-in challenges last
`PASSKEY_SIGNIN_CHALLENGE_TTL_SECONDS` (default 300); the others last
`WEBAUTHN_CHALLENGE_TTL_SECONDS`. Sign-in failures are
`401 UNAUTHENTICATED`, except a credential the server does not know, which is
`401 PASSKEY_NOT_RECOGNIZED` (for example the Quick Unlock credential was
picked). Registration failures are `422 WEBAUTHN_CHALLENGE_INVALID` or
`422 WEBAUTHN_VERIFICATION_FAILED`; `409 PASSKEY_ALREADY_REGISTERED` and
`409 PASSKEY_LIMIT_REACHED` (10 per user) are conflicts. A duplicate registration
leaves the existing passkey in place.

`GET /api/v1/me/devices` lists coarse device metadata grouped by the opaque
client-generated `device_id`. A device is `active` when it has an unexpired,
unrevoked session, and its metadata comes from its most recent active session.
Otherwise its most recent session determines whether it is `expired` or
`revoked`. `quick_unlock.status` is `enabled`, `pending`, or `not_enabled`.
A device with an active or pending Quick Unlock enrollment stays listed even
after its last session is pruned. That row uses the label `Device`, the session
status `expired`, and null `client_type`, `expires_at`, and `revoked_at` fields.
Its `created_at` and `last_seen_at` come from enrollment and Quick Unlock use.

`DELETE /api/v1/me/devices/{device_id}` is session-only and recent-auth-protected.
It revokes all sessions and active or pending Quick Unlock credentials for the
device in one transaction, including devices without session history. Removal
can be retried while a session or credential row still identifies the device.
An unknown device returns `404 DEVICE_NOT_FOUND`. Sign-out revokes only
the current session; removing a device is the stronger operation. Revocation
prevents future authenticated sync but does not claim remote cryptographic
erasure of data already learned by that device.
