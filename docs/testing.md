# Backend testing

## Test layers

- Core PHP and domain regressions run through `scripts/test_all.php`.
- The privacy parity harness executes the authoritative backend fixtures from
  `tests/fixtures/privacy-parity` against a dedicated MariaDB test database.
- Privacy boundary checks verify logging safety, state guards, Vault wrapper
  behavior, encrypted-record persistence, batch atomicity, encrypted-by-default
  setup, and the encrypted-only runtime boundary.
- The client parity runner verifies 80/80 high-priority invariants across 24
  logical groups and 25 scenarios; the corpus contains 83 invariant IDs in
  total.
- Browser tests cover Vault crypto, canonical AAD, encrypted-record tamper
  and revision failures, encrypted-by-default setup, encrypted sync, and
  transaction/Fund behavior after reload and relock.

## Backend commands

Run from `budget-backend/`. The suite needs no database:

```bash
php scripts/test_all.php
```

[`scripts/test_all.php`](../scripts/test_all.php) composes the core,
contract, privacy-boundary, and parity-fixture scripts. Run one of those
scripts directly when investigating a single boundary.

### Database-backed scripts

These scripts write to a real MariaDB/MySQL database and refuse to run unless
`PRIVACY_PARITY_TEST=1` is set and `DB_DSN` names a database ending in
`_privacy_parity_test`. Create an empty database with that suffix, load
`schema.sql` into it, then run:

```bash
export PRIVACY_PARITY_TEST=1
export DB_DSN='mysql:host=127.0.0.1;port=3306;dbname=budget_privacy_parity_test;charset=utf8mb4'
export DB_USER='<test user>' DB_PASS='<test password>'

php scripts/test_vault_foundations.php
php scripts/test_vault_initialization_concurrency.php
php scripts/test_encrypted_record_substrate.php
php scripts/test_encrypted_record_batch.php
php scripts/test_encrypted_record_sync_compaction.php
php scripts/test_encrypted_by_default_lifecycle.php
php scripts/test_session_reauthentication.php
php scripts/test_session_sliding_expiry.php
php scripts/test_retention_pruner.php
php scripts/test_vault_unlock_grace.php
php scripts/test_passkeys.php
php scripts/test_google_sign_in.php
php scripts/check_privacy_parity_fixtures.php
```

`test_passkeys.php` and the HTTP end-to-end test run real WebAuthn ceremonies
against a test-only software authenticator
([`scripts/support/SoftwareAuthenticator.php`](../scripts/support/SoftwareAuthenticator.php)):
an in-memory P-256 key that produces "none" attestations and signed assertions.
It is never loaded by the application.

### HTTP end-to-end tests

`scripts/test_http_e2e.php` starts a real PHP server and exercises health
probes, password sessions and CSRF, Vault setup, encrypted-record isolation,
Vault unlock grace, invitations, session maintenance (including sliding-expiry
cookie renewal), passkey registration, sign-in, re-authentication and removal,
Quick Unlock, and password reset. CI and the deployment
checks run it against a disposable database. Locally, create an empty database
named `budget_backend_e2e_test`, load `schema.sql`, and run:

```bash
BACKEND_E2E_TEST=1 \
DB_DSN='mysql:host=127.0.0.1;port=3306;dbname=budget_backend_e2e_test;charset=utf8mb4' \
DB_USER='<test user>' DB_PASS='<test password>' php scripts/test_http_e2e.php
```

The script creates accounts and records and does not remove them. Never point
it at application data.

The encrypted-record checks use URL-encoded legacy IDs for reads, updates, and
deletes. A concurrent single update and batch update for the same account
must both commit and appear in sync with consecutive sequence numbers.

### Migration recovery

Run `php scripts/test_migration_recovery.php` with `DB_DSN` pointing to an
empty `budget_migration_recovery_test` database. The test bootstraps it,
simulates an interrupted session migration, and checks that a retry preserves
the existing session proof and batch replay data. The MySQL CI and manual
MariaDB parity workflows each run it in a dedicated database.

When dependencies change, verify the HTTP fields the client relies on for the
affected journey. Quick Unlock's HTTP test checks that an active credential
and its pending replacement each get the correct stored PRF input under
the same encoded ID in `allowCredentials` and `evalByCredential`. The
software authenticator verifies signed WebAuthn ceremonies in these tests.
Physical-device coverage is documented in [Quick Unlock integration readiness](quick-unlock-integration-readiness.md).

### Session hardening checks

The required backend CI job runs the session, passkey, Google, retention, and
unlock-grace regressions on MySQL. The privacy parity workflow also exercises
them on MariaDB. The HTTP test enables strict enforcement, uses the configured
local browser origin, and keeps both session cookies. To validate an upgrade,
apply the session migration to a disposable database initialized from the
previous schema before starting the backend.

For local proxy acceptance, start PHP against a disposable parity database,
allow `http://127.0.0.1:3100` in `SESSION_WEB_ALLOWED_ORIGINS`, then run the
focused Playwright spec from the frontend with the parity database variables
exported.

```bash
BUDGET_SESSION_BROWSER_E2E=1 BACKEND_ORIGIN=http://127.0.0.1:18080 \
  npx playwright test --project=chromium tests/e2e/session-hardening.spec.ts
```

For staging acceptance, use an isolated Google OAuth client and a browser
routed through the Next.js proxy. Check that both cookies reach the browser,
an expired proof prompts for confirmation without discarding the pending
action, two tabs can recover the same CSRF token, and Google-only sign-in
still works when signed recent Google evidence is absent.

## Browser commands

Run from `budget-frontend/` with the parity database and local backend
available:

```bash
npm run test:client-parity
npm run test:vault-crypto
npm run test:encrypted-records
```

The browser crypto tests must demonstrate successful round trips plus failure
for altered AAD, IV, ciphertext, or record revision.

## Test safety

Use synthetic accounts only. Do not record passphrases, recovery secrets,
Vault keys, decrypted financial canaries, request bodies, or ciphertext in
test output or committed fixtures.
