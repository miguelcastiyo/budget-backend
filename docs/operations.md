# Backend operations

## Health and deployment

Use `/api/v1/health` for process health and `/api/v1/ready` for dependency and
readiness checks. Production requires PHP 8.3, PHP-FPM, Composer 2, MariaDB,
and Nginx. Composer is installed system-wide on the Lightsail host; the
deployment user owns the application files and runs Composer as that user.

Pushes to `main` trigger [Deploy Backend Production](../.github/workflows/deploy-production.yml).
The workflow runs the same Composer audit, HTTP tests, and authentication
regressions as pull request CI on PHP 8.3 before connecting to Lightsail over
SSH. It deploys the tested commit even if a newer commit reaches `main`
during validation. The workflow uses the existing `production` environment,
SSH secrets, and optional `APP_DIR` variable.

The deploy script installs the committed dependencies, checks platform
requirements, migrates the database, reloads PHP-FPM, and verifies health
and readiness. For a manual deployment of a specific tested commit, run this
as the deploy user on Lightsail:

```bash
cd /var/www/budget-backend
DEPLOY_SHA=YOUR_TESTED_COMMIT_SHA bash scripts/deploy_production.sh
```

Keep `openapi.yaml`, `schema.sql`, and migration files aligned in the same change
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

## Security updates

### Composer dependencies

Use [Composer 2](https://getcomposer.org/download/) locally to audit the
committed dependencies and update the packages named in an advisory. For
example, to update Symfony Serializer within the project's PHP constraints:

```bash
bash scripts/composer_security.sh check
bash scripts/composer_security.sh update symfony/serializer
git diff -- composer.json composer.lock
php scripts/test_all.php
```

Commit the lockfile and open a pull request. CI audits it again, and merging
to `main` deploys the tested lockfile automatically. In the GitHub repository
settings, enable the dependency graph, Dependabot alerts, and Dependabot
security updates so advisories can open a pull request even between pushes.
The Dependabot configuration limits its Composer pull requests to security
updates. [GitHub setup guide](https://docs.github.com/en/code-security/how-tos/secure-your-supply-chain/secure-your-dependencies/configure-security-updates)

### Local PHP on macOS

For the current Homebrew PHP 8.5 setup, use the versioned formula to stay on
8.5 when Homebrew's default PHP moves to a newer branch. Use `brew install`
on the first run and `brew upgrade` thereafter. Add the formula's `bin`
directory to your shell startup file if you want this version in new shells.
Use `php@8.3` in the same commands for parity with production.

```bash
brew update
if brew list --versions php@8.5 >/dev/null 2>&1; then
  brew upgrade php@8.5
else
  brew install php@8.5
fi
export PATH="$(brew --prefix php@8.5)/bin:$PATH"
php -v
```

### PHP on Lightsail

The Lightsail host's package manager owns PHP security updates. First check
the OS, package source, and installed CLI and FPM versions. These commands
apply when the host uses Ubuntu and APT manages PHP 8.3.

```bash
cat /etc/os-release
sudo apt-get update
apt-cache policy php8.3-cli php8.3-fpm
dpkg-query -W php8.3-cli php8.3-fpm
```

For Ubuntu 24.04 with Ubuntu's own PHP packages, Canonical fixed the December
2026 advisories in package version `8.3.6-0ubuntu0.24.04.15`. Compare the APT
package revision because Ubuntu backports fixes. If PHP comes from another
repository, check that vendor's fixed package version and update policy.
[Ubuntu security notice](https://ubuntu.com/security/notices/USN-9888-1)

If a patched candidate is available, list all installed packages built from
the `php8.3` source package, including installed modules such as MySQL and
OPcache. Run the preview first, then apply the update during a maintenance
window and verify PHP-FPM and the API.

```bash
mapfile -t php_packages < <(
  dpkg-query -W -f='${db:Status-Abbrev}\t${source:Package}\t${binary:Package}\n' |
    awk '$1 == "ii" && $2 == "php8.3" { print $3 }'
)
printf '%s\n' "${php_packages[@]}"
apt-get -s install --only-upgrade "${php_packages[@]}"
```

In the same Bash shell, after reviewing the preview:

```bash
sudo apt-get install --only-upgrade "${php_packages[@]}"
dpkg-query -W "${php_packages[@]}"
systemctl is-active php8.3-fpm
curl -fsS https://api-budget.miguelcastillo.info/api/v1/health
curl -fsS https://api-budget.miguelcastillo.info/api/v1/ready
```

Enable ongoing Ubuntu security updates once as a host administrator. Select
Yes when prompted to enable automatic updates and confirm
that the dry run includes the origin that provides PHP. Review
`Unattended-Upgrade::Automatic-Reboot` and schedule any required server
reboots during maintenance. The production deploy key needs only its
existing deployment permissions.
[Ubuntu automatic updates guide](https://ubuntu.com/server/docs/how-to/software/automatic-updates/)

```bash
sudo apt-get install unattended-upgrades
sudo dpkg-reconfigure --priority=low unattended-upgrades
sudo systemctl enable --now apt-daily.timer apt-daily-upgrade.timer
systemctl list-timers apt-daily.timer apt-daily-upgrade.timer
sudo unattended-upgrade --dry-run --debug
```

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

## Session hardening rollout

1. Apply `20261222_harden_session_authentication.sql` before deploying the PHP
   code. The migration keeps existing session credentials and expiry dates.
   If it was interrupted before recording completion, rerun
   `php scripts/migrate.php` to apply its remaining schema changes.
2. Set `SESSION_WEB_ALLOWED_ORIGINS` to the exact browser application origins,
   including the scheme and any non-default port. Configure local origins
   separately from production. Confirm that the proxy preserves the browser
   Origin and separate Set-Cookie response headers.
3. Deploy the client updates with the additive backend. An explicit
   `SESSION_HARDENING_ENFORCED=0` temporarily permits the previous recent-auth
   checks and browser sign-in contract during a coordinated rollout. Confirm
   that the staging Google client returns the challenge `nonce` in the ID
   token. Verify password, passkey and Google confirmation, native proof
   headers, and Google-only onboarding before restoring enforcement.
4. Enable `SESSION_HARDENING_ENFORCED=1` and monitor aggregated sign-in latency,
   auth 401 and 403 rates, and Google confirmation failures. Existing sessions
   can keep working for ordinary requests and may require confirmation at
   their first sensitive action. Keep the additive migration during rollback.

### Google recent authentication

Google confirmation counts as recent authentication when the ID token carries
the nonce of a fresh, single-use challenge bound to the session, and its `iat`
is no earlier than the challenge (see `GoogleSessionChallenge`). The backend
does not use Google's `auth_time` claim. Google sets it to the user's last
Google Account sign-in on that device or browser, not to the Sign in with Google
tap, and Google does not support forced reauthentication. Checking it locked
out Google-only accounts on any device signed into Google for longer than
`RECENT_AUTH_WINDOW_SECONDS`. See
[Google's security bundle](https://developers.google.com/identity/siwg/security-bundle).

Security trade-off: Google confirmation proves that someone at a browser with a
live Google session for the account completed a Google ceremony for this Budget
session within the challenge lifetime. It still stops a stolen Budget session
token used elsewhere and replay of an old Google token. It does not stop someone
who holds an unlocked device that is already signed into Google. Financial data
still needs the Vault passphrase or Quick Unlock to decrypt.

When investigating `GOOGLE_REAUTH_REQUIRED`, check for an expired or reused
challenge (more than five minutes between options and submission, or a retry
with the same challenge) and for server clock drift beyond
`GOOGLE_ID_TOKEN_CLOCK_SKEW_SECONDS`. Keep both session credentials, nonce
values, and Google tokens out of logs.

## Data retention prune

`scripts/prune_expired.php` deletes data the application no longer needs and
prints one JSON line of counts. Run it daily as the PHP-FPM user (the owner
of `storage/rate-limit/`, normally `www-data`), so it can remove the files
PHP-FPM creates, and send its output to syslog:

```bash
sudo crontab -u www-data -e
```

```cron
17 3 * * * cd /var/www/budget-backend && /usr/bin/php scripts/prune_expired.php 2>&1 | /usr/bin/logger -t budget-prune
```

Check runs with `journalctl -t budget-prune` (or `grep budget-prune /var/log/syslog`).

| Data | Removed when |
| --- | --- |
| `user_sessions` (unlock grace keys cascade) | expired or revoked more than `RETENTION_EXPIRED_DAYS` (30) ago |
| `vault_unlock_grace_keys` | reached the configured idle timeout or maximum age while grace is enabled, even if the session is still live |
| `email_change_requests`, `password_reset_requests` | expired more than `RETENTION_EXPIRED_DAYS` ago |
| `webauthn_challenges`, `passkey_challenges`, `google_session_challenges` | expired more than a day ago |
| `encrypted_record_batches` (replay results, contain ciphertext) | created more than `RETENTION_BATCH_REPLAY_DAYS` (7) ago |
| `audit_logs` | created more than `AUDIT_LOG_RETENTION_DAYS` (365) ago; `0` keeps them forever, never fewer than 30 days |
| rate-limit and proxy-monitor files in `RATE_LIMIT_STORAGE_PATH` | untouched for a day |

Pruned sessions drop out of device history. Active and pending Quick Unlock
enrollments remain visible and removable in Settings after session pruning.
The script is safe to rerun and refuses to run alongside itself. Snapshot
copies remain until the snapshot-retention boundary above.

## Password reset email delivery

Password reset requests commit before any email delivery. To enable background
delivery with retries, apply the database migration, generate a dedicated key
with `openssl rand -hex 32`, and set `PASSWORD_RESET_DELIVERY_KEY` in protected
configuration shared by PHP-FPM and the worker. Install the following cron job
with the same database, `APP_URL`, and mail transport configuration as the API.
Install and verify the worker before enabling the key in the API.

```cron
* * * * * cd /var/www/budget-backend && /usr/bin/php scripts/send_password_reset_emails.php 2>&1 | /usr/bin/logger -t budget-password-reset
```

Without a key, the API attempts delivery inline after the transaction commits.
With a key, the reset row serves as the queue entry and the API returns `202`
without contacting the provider. A worker handles up to 10 jobs per run, retries
failed sends after a minute, and skips expired or superseded requests. Overlapping
workers on the same database do not process the same queue concurrently.
If the provider accepted a message just before the worker stopped, a retry may
send another copy of the same single-use link. Worker output contains counts
only. Watch the `retrying` count and `password_reset_delivery_failed` events.

The database stores only the reset token hash. The dedicated key lets the worker
reproduce a queued link and must be kept outside database backups. To rotate it,
disable queueing in the API first and let a worker with the old key drain pending
jobs through delivery or expiry. Then install the replacement key in both places.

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

Audit writes inside a transaction roll back with the operation if the insert
fails. If a write fails after the operation has committed, the API preserves the
committed result and emits an `audit_write_failed` warning with the action and
exception type. Use that event to investigate missing audit rows.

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
