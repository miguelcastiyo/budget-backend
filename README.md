# Budget API

## Current documentation

- [Architecture](docs/architecture.md)
- [Privacy model](docs/privacy.md)
- [Encryption architecture](docs/encryption.md)
- [Privacy migration](docs/migration.md)
- [Vault unlock grace](docs/unlock-grace.md)
- [Passkey sign-in](docs/passkeys.md)
- [Backend testing](docs/testing.md)
- [Backend operations](docs/operations.md)
- [API contract](openapi.yaml) (source of truth)
- [Human-readable API context](api_v1.md)

Financial data is application data, not operational telemetry. Never log
request/response bodies or financial field values; operational events must use
the approved metadata allow-list. Cryptographic keys, recovery material,
authorization/session secrets, and ciphertext blobs must never be logged.

New accounts are encrypted by default: they begin in `vault_setup_required`,
complete Vault and Recovery Code setup, and transition directly to `encrypted`.
Existing legacy accounts retain the separate migration path.

## What is implemented

The public backend surface is limited to account, security, operational, and
encrypted-record concerns:

- Invite-only authentication, sessions, password reset, and account deletion.
- Passkey sign-in (Face ID / Touch ID) as an add-on to password or Google
  ([docs/passkeys.md](docs/passkeys.md)).
- Profile, preferences, onboarding status, email changes, and Google conversion.
- Vault setup, passphrase and recovery metadata, migration status, Quick Unlock,
  unlock grace ([docs/unlock-grace.md](docs/unlock-grace.md)), device
  lifecycle, and privacy-safe operational status.
- Session-authenticated audit-log access.
- Encrypted financial record create, update, delete, batch, sync, revision, and
  conflict handling.

Financial product behavior—transactions, taxonomy, recurring items, budgets,
funds, savings plans, closeouts, metrics, and CSV contents—is owned by the
encrypted frontend authority. The former plaintext routes, services, and tables
have been removed. All endpoints are served under `/api/v1`.

## Auth modes
- Cookie session: `sid` cookie (`session_id.secret`)
- Session header: `Authorization: Session <session_id.secret>`
- Cookie-session writes (`POST`, `PUT`, `PATCH`, `DELETE`) require `X-CSRF-Token` from `session.csrf_token`.
- Missing/invalid CSRF token on cookie-session writes returns `403 FORBIDDEN`.
- Sessions use sliding expiry. An authenticated request made after the
  last-seen interval (`SESSION_LAST_SEEN_UPDATE_INTERVAL_SECONDS`) extends the
  session to `SESSION_TTL_HOURS` from now, capped at `SESSION_MAX_AGE_DAYS`
  after sign-in (default 90; `0` restores fixed expiry). Cookie sessions get the
  `sid` cookie re-sent with the new `Max-Age` on that response. The maximum
  age also caps initial issuance when positive.
- Sensitive operations require separate recent-authentication proof. Browser
  sign-in uses an explicit allowed origin. See [API auth contracts](api_v1.md#recent-authentication)
  and [session hardening rollout](docs/operations.md#session-hardening-rollout).

## Invite acceptance UX requirement
- Invite links must open an invite-acceptance experience, not a plain sign-in screen.
- When the frontend receives an `invite_token`, it must keep the user in invite mode until the invite is accepted or rejected.
- The frontend should call `GET /api/v1/auth/invitations/preview?invite_token=...` before rendering the invite form.
- The preview response is the source of truth for the initial invite branch:
- invited `gmail.com` / `googlemail.com` addresses map to `preferred_auth_provider: "google"`
- all other addresses map to `preferred_auth_provider: "password"`
- Keep the non-primary branch secondary so Gmail and non-Gmail invitees do not see the same mixed setup UI by default.
- The invite screen must support both branches:
- `Continue with Google` calls `POST /api/v1/auth/invitations/accept-google`.
- `Set password` calls `POST /api/v1/auth/invitations/accept-password`.
- New non-Google invitees must never be asked to sign in with an existing password before account creation.
- The password branch should prefill and lock the invited email, collect `display_name`, `password`, and `client_type`, and explain that this creates the account.
- The visual treatment should match the app's existing sign-in look and feel rather than sending users to a separate utilitarian form.
- The invite screen must be mobile optimized, including iPhone Safari and installed iOS web app viewport behavior:
- no clipped CTA or keyboard-covered submit button
- no horizontal overflow
- safe-area aware bottom spacing
- large tap targets and a single-column layout
- the primary action remains visible and usable on narrow screens

## Local setup
1. Copy env file:
```bash
cp .env.example .env
```

2. Configure DB credentials in `.env`.
Use `DB_CONNECT_TIMEOUT_SECONDS` to keep failed database connections bounded:
```bash
DB_DSN=mysql:host=127.0.0.1;port=3306;dbname=budget;charset=utf8mb4
DB_USER=root
DB_PASS=
DB_CONNECT_TIMEOUT_SECONDS=5
```

Also configure Google client IDs used by your app:
```bash
GOOGLE_CLIENT_IDS=your-web-client-id.apps.googleusercontent.com,your-ios-client-id.apps.googleusercontent.com
GOOGLE_CERTS_CACHE_PATH=storage/google-certs-cache.json
GOOGLE_ID_TOKEN_CLOCK_SKEW_SECONDS=300
```
Configure account recovery:
```bash
PASSWORD_RESET_TOKEN_TTL_MINUTES=30
```
Configure runtime/security flags:
```bash
APP_ENV=local # set to production in prod
APP_DEBUG=true # set to false in prod
SESSION_COOKIE_SECURE= # true|false, empty = auto by APP_ENV
TRUSTED_PROXY_SECRET= # shared with the frontend proxy; empty = always use REMOTE_ADDR
```

### Client IP and proxy trust

Rate limiting, audit logs and session records all identify the client through
`App\Http\RequestOrigin`. The backend never reads `X-Forwarded-For` or
`X-Forwarded-Proto`.

- Requests without a valid proxy secret (direct browser calls, native clients,
  monitors) are identified by `REMOTE_ADDR`, so nginx must pass the real TCP
  peer (`fastcgi_param REMOTE_ADDR $remote_addr;`, the default) and must not
  rewrite it with `real_ip_header`.
- The frontend's Next.js proxy (`budget-frontend/proxy.ts`) forwards
  `/api/v1/*` from Vercel. It sends `X-Budget-Proxy-Secret`,
  `X-Budget-Client-IP` and `X-Budget-Client-Proto`. The backend honors the
  last two only when the secret matches `TRUSTED_PROXY_SECRET` (constant-time
  compare, minimum 32 characters). It also forwards the separate
  `X-Budget-Device-ID` hint so sessions from one browser are grouped together.
- Generate the secret with `openssl rand -hex 32` and set the same value as
  `TRUSTED_PROXY_SECRET` in the backend environment and in the Vercel project
  (server-only, never `NEXT_PUBLIC_`). Rotate by updating both.
- The proxy sends trust headers only when running on Vercel, because Vercel's
  edge sets the client IP headers it reads. Locally, the backend sees the
  Next.js server's address.
- A rejected secret never fails the request. It falls back to `REMOTE_ADDR`
  and is logged as `proxy_secret_rejected` (throttled; see
  [docs/operations.md](docs/operations.md#monitoring)).
- To check production, sign in on a phone over cellular, then look at the newest
  `user_sessions.ip_address` (or the sign-in entry from
  `GET /api/v1/me/audit-logs`). It should be the phone's public IP, not an AWS
  address. The backend logs should have no `proxy_secret_rejected` lines.

Configure WebAuthn (Quick Unlock and passkey sign-in) explicitly:
```bash
WEBAUTHN_RP_ID=budget.example.com
WEBAUTHN_RP_NAME=Budget
WEBAUTHN_ALLOWED_ORIGINS=https://budget.example.com
WEBAUTHN_CHALLENGE_TTL_SECONDS=60
```
Production requires a non-wildcard HTTPS origin whose host is the RP ID or a
subdomain of it. The backend fails closed when these values are missing or
invalid; it never derives trust from request headers. Local development may
use the localhost values in `.env.example`.

Vault unlock grace (reopen the Vault after a reload without Quick Unlock):
```bash
VAULT_UNLOCK_GRACE_IDLE_SECONDS=600   # 0 disables the feature
VAULT_UNLOCK_GRACE_MAX_HOURS=12
RATE_LIMIT_UNLOCK_GRACE_MAX=30
RATE_LIMIT_UNLOCK_GRACE_WINDOW_SECONDS=600
```

Passkey sign-in (shares the WebAuthn settings above):
```bash
PASSKEY_SIGNIN_CHALLENGE_TTL_SECONDS=300   # autofill sign-in waits on the user; 1-600
RATE_LIMIT_PASSKEY_OPTIONS_MAX=30          # per client IP, per window
RATE_LIMIT_PASSKEY_OPTIONS_WINDOW_SECONDS=60
RATE_LIMIT_PASSKEY_CHANGE_MAX=20           # register/remove/reauth options, per session
RATE_LIMIT_PASSKEY_CHANGE_WINDOW_SECONDS=600
```
Passkey sign-in attempts (`POST /auth/sessions/passkey`) share the
`RATE_LIMIT_AUTH_*` sign-in limit with password and Google sign-in.

Configure backend error reporting:
```bash
ERROR_ALERT_WEBHOOK_URL= # optional Slack, Discord, or generic webhook URL for 5xx exceptions
ERROR_ALERT_WEBHOOK_FORMAT=json # json|slack|discord
ERROR_ALERT_TIMEOUT_SECONDS=2
```
Configure email delivery:
```bash
MAIL_TRANSPORT=log # use `resend` for real delivery
MAIL_FROM_EMAIL=no-reply@example.com
MAIL_FROM_NAME=Budget App
MAIL_LOG_PATH=storage/mail.log
RESEND_API_KEY=
```
Configure auth/invite rate limiting:
```bash
RATE_LIMIT_AUTH_MAX=10
RATE_LIMIT_AUTH_WINDOW_SECONDS=60
RATE_LIMIT_INVITE_ACCEPT_MAX=10
RATE_LIMIT_INVITE_ACCEPT_WINDOW_SECONDS=60
RATE_LIMIT_INVITE_CREATE_MAX=10
RATE_LIMIT_INVITE_CREATE_WINDOW_SECONDS=3600
RATE_LIMIT_PASSWORD_RESET_REQUEST_MAX=5
RATE_LIMIT_PASSWORD_RESET_REQUEST_WINDOW_SECONDS=600
RATE_LIMIT_PASSWORD_RESET_CONFIRM_MAX=10
RATE_LIMIT_PASSWORD_RESET_CONFIRM_WINDOW_SECONDS=600
RATE_LIMIT_EMAIL_CHANGE_REQUEST_MAX=5
RATE_LIMIT_EMAIL_CHANGE_REQUEST_WINDOW_SECONDS=600
RATE_LIMIT_EMAIL_CHANGE_VERIFY_MAX=10
RATE_LIMIT_EMAIL_CHANGE_VERIFY_WINDOW_SECONDS=600
RATE_LIMIT_AUTH_CONVERT_MAX=5
RATE_LIMIT_AUTH_CONVERT_WINDOW_SECONDS=600
RATE_LIMIT_PROFILE_CHANGE_MAX=30
RATE_LIMIT_PROFILE_CHANGE_WINDOW_SECONDS=3600
RATE_LIMIT_STORAGE_PATH=storage/rate-limit
```
3. Create local storage paths if missing:

```bash
mkdir -p storage/rate-limit
touch storage/mail.log
```

4. Install committed PHP dependencies:

```bash
composer install --no-interaction
```

5. Apply schema:
```bash
php scripts/migrate.php
```

6. Seed first owner user:
```bash
php scripts/seed_owner.php you@example.com "Your Name" "StrongPassword123!"
```

7. Run server:
```bash
php -S localhost:8000 -t public
```

All endpoints are served under `/api/v1`; unprefixed paths return 404.

Health check:
```bash
curl http://localhost:8000/api/v1/health
```

Readiness check:
```bash
curl http://localhost:8000/api/v1/ready
```

## Production monitoring
Scheduled health checks, structured error logs, `X-Request-ID` tracing, and
webhook alerts are described in [Backend operations](docs/operations.md#monitoring).

## Google auth
Google endpoints now require a real Google ID token (`google_id_token`).
The backend verifies the JWT locally against cached Google signing certificates and checks `GOOGLE_CLIENT_IDS` for audience validation.
The certificate cache defaults to `storage/google-certs-cache.json`.

## Auth identity transition
`auth_identities` and `password_credentials` are the sole login authority.
`users` contains only Budget account/profile data. `GET /me/auth-methods` is
the provider-neutral method inventory. See
[`docs/auth-identity-transition.md`](docs/auth-identity-transition.md) and run
`php scripts/verify_auth_identity_retirement.php` after deployment.
Password and Google methods can be managed with recent authentication. Each account must retain one of these methods.

## Email delivery
- `MAIL_TRANSPORT=log`: writes emails to `storage/mail.log` (local dev default)
- `MAIL_TRANSPORT=resend`: sends email through Resend. Set `RESEND_API_KEY` and `MAIL_FROM_EMAIL`. Unknown transport names and failed log writes return an error.
- Invite creation and email-change requests both send email as part of request handling.
- Invite creation and invite listing require the `owner` role. Invites can assign `admin` or `member`.

## Notes
- The schema supports MySQL and MariaDB. Record IDs and other case-sensitive identifiers use binary collations.
- `scripts/migrate.php` is safe for repeat runs. On an empty database it applies `schema.sql` (the baseline) and records any migration files as applied; on an existing database it applies new `migrations/*.sql` files in filename order. It refuses a database that has tables but no `schema_migrations` ledger.
- The pre-baseline migration history (49 files, 2026-03 to 2026-08) was squashed into `schema.sql`; the original files remain in git history.
- Invitation links, password-reset links, and email verification codes are delivered by email. Native sessions return their credentials in the API response.
- Session create/sign-in responses include `session.csrf_token` for cookie-session CSRF protection.
- Session cookie is always `HttpOnly` + `SameSite=Lax`; `Secure` is enabled when `SESSION_COOKIE_SECURE=true` (or auto-enabled in production when unset).
- Auth, invitation, profile-change, email-change, and account-conversion endpoints are rate limited and return `429 RATE_LIMITED` when exceeded, with a
  `Retry-After` header and a message that names the wait.
- Password reset emails are generic for unknown emails to avoid account enumeration. Completed resets revoke existing sessions and are audit logged.
- Audit logs are recorded for invite acceptance/creation, profile updates, email changes, and account conversion to Google sign-in. Historical API-key audit rows remain readable. Owner/admin sessions can read recent events with `GET /me/audit-logs`.
- Security headers are attached to API responses (`X-Content-Type-Options`, `X-Frame-Options`, CSP, etc.). HSTS is added on HTTPS requests.
- Backend server errors use structured JSON logs and can send optional webhook alerts when `ERROR_ALERT_WEBHOOK_URL` is configured.
- In local development with `MAIL_TRANSPORT=log`, check `storage/mail.log` for invite tokens and verification codes.
- Google sign-in/accept stores Google `picture` claim into `users.avatar_url` when available, and returns `avatar_url` on auth + `/me` responses.
- Auth and profile responses include `user_preferences` with `appearance.theme` (light, dark or system) and `appearance.accent` (color theme, default `sage`).
- The frontend saves display mode and color theme changes to the account through `PATCH /me/preferences`.
- API/model changes must update `openapi.yaml` in the same change set; `api_v1.md` is secondary human-readable backend context.
- Contract/spec docs live in `openapi.yaml` (source of truth) and `api_v1.md`.
- See [Backend operations](docs/operations.md) for deployments, rollbacks, and PHP and Composer security updates.

### Tests

```bash
php scripts/test_all.php
```

Database-backed and HTTP end-to-end tests, and the disposable databases they
require, are described in [Backend testing](docs/testing.md).
