# Backend operations

## Health and deployment

Use `/api/v1/health` for process health and `/api/v1/ready` for dependency and
readiness checks. Production requires PHP 8.3, PHP-FPM, Composer 2, MariaDB,
and Nginx. Composer is installed system-wide on the Lightsail host; the
deployment user owns the application files and does not run normal Composer
installs with `sudo`.

The existing deployment script reconstructs the exact committed dependency set
before any database or runtime change:

```bash
git pull --ff-only origin main
composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction
composer check-platform-reqs --no-dev
test -f vendor/autoload.php
php scripts/migrate.php
sudo systemctl reload php8.3-fpm
curl https://api-budget.miguelcastillo.info/api/v1/health
curl https://api-budget.miguelcastillo.info/api/v1/ready
```

Any Composer, platform, autoload, migration, or PHP-FPM failure stops the
deployment before the health checks. The script never runs `composer update`
and never uses `--ignore-platform-reqs`. Keep
`openapi.yaml`, `schema.sql`, and migration files aligned in the same change
when an API or database contract changes.

### Rollback dependency set

When checking out or reverting an earlier backend revision, reconstruct that
revision's committed dependency set before restarting PHP-FPM:

```bash
composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction
composer check-platform-reqs --no-dev
test -f vendor/autoload.php
```

Both `composer.json` and `composer.lock` are versioned. Never manually edit
`vendor/` and never run `composer update` during rollback.

## Monitoring

`.github/workflows/monitor-production.yml` runs
[`scripts/check_production_health.sh`](../scripts/check_production_health.sh)
every 10 minutes and opens or closes a GitHub issue titled
`Production health check failing`. It checks:

- backend liveness and readiness at `https://api-budget.miguelcastillo.info/api/v1/health` and `/api/v1/ready`;
- the same probes through the frontend proxy at `https://budget.miguelcastillo.info/api/v1/...`;
- Google sign-in reachability, expecting a fast `422` from
  `POST /api/v1/auth/sessions/google` with an empty JSON body.

Override the URLs with the GitHub Actions variables `PROD_FRONTEND_URL` and
`PROD_BACKEND_URL`.

`/api/v1/health` does not connect to MariaDB; `/api/v1/ready` returns `503`
when MariaDB cannot be reached. Backend 5xx exceptions are written as
structured JSON logs with `event=server_error`, a stable `fingerprint`, and
`request_id`. Every API response carries `X-Request-ID`; use it to find the
matching log entry. Set `ERROR_ALERT_WEBHOOK_URL` (with
`ERROR_ALERT_WEBHOOK_FORMAT=slack|discord|json`) to alert on 5xx exceptions
independently of the scheduled checks.

A frontend proxy secret that fails verification is logged as
`event=proxy_secret_rejected` (warning), at most once per 5 minutes per
`result`:

- `mismatch`: the Vercel and backend `TRUSTED_PROXY_SECRET` values differ.
- `backend_secret_unset_or_weak`: Vercel sends a secret, but the backend's is
  unset or shorter than 32 characters.

Either way, requests still succeed. The backend uses `REMOTE_ADDR`, so every
browser user shares Vercel's IPs for rate limits and session records. The
monitor's probes through the frontend trigger the check, so a mismatch shows
up within minutes of a deploy. The secret value is never logged. See the
README, "Client IP and proxy trust".

The following launch-monitoring check reports privacy-state counts only and
does not expose financial data:

```bash
php scripts/report_privacy_state_counts.php
```

## Backups and retention

Production stores MariaDB on the Lightsail instance disk and retains the
latest seven daily automatic instance snapshots. Verify that a replacement
instance can be restored before making a system-wide privacy claim. Dropping
the plaintext tables does not remove historical snapshot copies before the
retention boundary expires.

Before launch, perform a non-production replacement-instance restore and
record the snapshot date, migration status, privacy-state counts, session
revocation review, wrapper vintage, and whether legacy plaintext is present.
An arbitrary old snapshot is not automatically safe to become authoritative:
it may predate encrypted cutover, resurrect revoked sessions, or contain old
wrappers. Review migrations and privacy state before any DNS or authority
switch.

## Logging and audit safety

Operational events use allow-listed metadata only. Never log request/response
bodies, financial values, raw Vault keys, passphrases, recovery secrets,
ciphertext, or wrapped-key material. Run the logging pattern check when
changing controllers, privacy services, error reporting, or audit events:

```bash
php scripts/check_privacy_logging_patterns.php
php scripts/test_privacy_operational_boundaries.php
```

Audit rows may identify an event, actor type, target type, target identifier,
and safe counters/status values. They must not become a second financial data
store.

## Incident boundaries

Encrypted records are the only financial authority; never restore plaintext
writes. If an encrypted device is revoked, future authenticated sync is blocked, but remote
cryptographic erasure is not claimed for data already learned by that device.

## Quick Unlock operations

Quick Unlock is opt-in and convenience-only. The durable recovery paths remain
the Vault passphrase and Recovery Code.

For enrollment or assertion failures, check only coarse operational facts:
the production RP ID, exact HTTPS allowed origin, recent-auth status, active
session/device binding, challenge expiry, credential status, and whether the
client reports PRF support. Do not inspect request bodies, credential payloads,
PRF output, wrapped keys, Vault keys, or financial plaintext.

Removing a device is stronger than signing out. The device lifecycle service
revokes all sessions and active/pending Quick Unlock credentials for that
opaque device ID in one transaction. A current-device removal also requires
the client to clear its private runtime.

For a feature rollback, hide Quick Unlock enrollment/use in the frontend or
disable its routes so they fail closed. Do not delete Vault metadata, rotate
wrappers, or remove credentials solely to roll back the UI; passphrase and
Recovery Code access must remain unaffected.

Production configuration is explicit:

```text
APP_ENV=production
APP_DEBUG=false
WEBAUTHN_RP_ID=<production RP ID>
WEBAUTHN_RP_NAME=Budget
WEBAUTHN_ALLOWED_ORIGINS=https://<exact-production-origin>
WEBAUTHN_CHALLENGE_TTL_SECONDS=60
```
