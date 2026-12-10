# Backend architecture

## Runtime

The backend is a PHP application backed by MariaDB. `src/Core/App.php` wires
authentication, request routing, controllers, domain services, repositories,
audit logging, and monitoring. `public/index.php` is the HTTP entry point.

The durable database schema is defined by [`schema.sql`](../schema.sql), the
baseline for new databases. Later changes go in [`migrations/`](../migrations/)
and are applied by `scripts/migrate.php`. `openapi.yaml` is
the API/model source of truth; [`api_v1.md`](../api_v1.md) provides supporting
human-readable context.

## Request and authority flow

1. The request is authenticated as a cookie session (`sid`) or a session
   header (`Authorization: Session …`) according to the route policy. Cookie
   writes also require `X-CSRF-Token`.
2. Controllers validate the request shape and delegate to services.
3. Services enforce user ownership, privacy state, recent-authentication,
   revision, and mutation-idempotency rules.
4. Repositories perform parameterized database reads/writes inside the
   transaction boundary selected by the service.
5. Audit and operational logging receive metadata only; request bodies and
   financial values are not logged.

The public financial authority is the opaque encrypted-record API. The browser
decrypts records and applies financial rules locally; the backend does not
derive financial totals from ciphertext. The former server-readable financial
controllers, services, and tables have been removed; `schema.sql` contains only
account, authentication, Vault, Quick Unlock, encrypted-record, and audit tables.

## Current route groups

All routes are served under `/api/v1`.

- `/auth/*` handles invitations, password and Google sessions, re-authentication,
  and password reset.
- `/me`, `/me/auth-methods/*`, `/me/preferences`, `/me/onboarding-state`,
  `/me/setup-status`, and `/me/email-change/*` manage the account and profile.
- `/me/privacy` reports the current privacy state.
- `/me/vault` creates and reads Vault metadata and replaces passphrase or
  recovery wrappers. `/me/vault/quick-unlock/*` manages WebAuthn Quick Unlock.
- `/me/devices` lists and revokes devices.
- `/me/encrypted-records/*` creates, reads, updates, deletes, batches, and
  synchronizes opaque encrypted records.
- `/me/audit-logs` returns recent audit events to owner/admin sessions.
- `/health` and `/ready` are the liveness and readiness probes.

`openapi.yaml` is the complete route contract.

## Privacy authority

`users.financial_privacy_state` is either `vault_setup_required` or
`encrypted`. Vault setup moves an account to `encrypted` in one transaction;
encrypted-record routes require the `encrypted` state. Encrypted record
revisions and per-user sync sequences are the only financial concurrency
counters.
