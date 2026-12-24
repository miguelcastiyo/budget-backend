#!/usr/bin/env bash
set -euo pipefail

APP_DIR="${APP_DIR:-/var/www/budget-backend}"
BRANCH="${BRANCH:-main}"

BACKEND_URL="${BACKEND_URL:-https://api-budget.miguelcastillo.info}"
MAX_TIME="${MAX_TIME:-20}"
HEALTH_RETRIES="${HEALTH_RETRIES:-3}"
HEALTH_RETRY_SLEEP_SECONDS="${HEALTH_RETRY_SLEEP_SECONDS:-5}"
PHP_FPM_SERVICE="${PHP_FPM_SERVICE:-php8.3-fpm}"

check_backend_health() {
  local check_name="$1"
  local path="$2"

  local url="${BACKEND_URL%/}${path}"
  local attempt=1

  while (( attempt <= HEALTH_RETRIES )); do
    local body_file
    body_file="$(mktemp)"

    local http_status="000"
    if http_status="$(
      curl \
        --silent \
        --show-error \
        --max-time "$MAX_TIME" \
        --output "$body_file" \
        --write-out '%{http_code}' \
        "$url"
    )"; then
      : # http_status already set
    else
      http_status="000"
    fi

    if [[ "$http_status" == "200" ]] && grep -q '"ok"[[:space:]]*:[[:space:]]*true' "$body_file"; then
      rm -f "$body_file"
      return 0
    fi

    if (( attempt < HEALTH_RETRIES )); then
      rm -f "$body_file"
      sleep "$HEALTH_RETRY_SLEEP_SECONDS"
      attempt=$(( attempt + 1 ))
      continue
    fi

    echo "Backend health verification failed: $check_name" >&2
    echo "URL: $url" >&2
    echo "Expected: HTTP 200 and body containing \"ok\":true" >&2
    echo "Actual HTTP status: $http_status" >&2
    if [[ -s "$body_file" ]]; then
      echo "--- response body (first 20 lines) ---" >&2
      head -n 20 "$body_file" >&2 || true
      echo "--------------------------------------" >&2
    else
      echo "Response body: (empty)" >&2
    fi
    rm -f "$body_file"
    echo "Hint: see docs/operations/production-health.md" >&2
    return 1
  done
}

cd "$APP_DIR"

if [[ -n "$(git status --porcelain --untracked-files=no)" ]]; then
  echo "Production checkout has tracked changes. Resolve them before deploying." >&2
  exit 1
fi
git fetch origin "$BRANCH"

target="$(git rev-parse FETCH_HEAD)"
if [[ -n "${DEPLOY_SHA:-}" ]]; then
  if [[ ! "$DEPLOY_SHA" =~ ^[0-9a-f]{40}$ ]] ||
    ! git merge-base --is-ancestor "$DEPLOY_SHA" "$target"; then
    echo "Validated deployment commit is not on origin/$BRANCH: $DEPLOY_SHA" >&2
    exit 1
  fi
  target="$DEPLOY_SHA"
fi

git checkout "$BRANCH"
if ! git merge-base --is-ancestor HEAD "$target"; then
  echo "Production checkout cannot fast-forward to $target" >&2
  exit 1
fi
git merge --ff-only "$target"

if ! command -v composer >/dev/null 2>&1; then
  echo "Composer 2 is required on the production host" >&2
  exit 1
fi
composer --version | grep -Eq 'Composer version 2\.'

composer install \
  --no-dev \
  --prefer-dist \
  --optimize-autoloader \
  --no-interaction

composer check-platform-reqs --no-dev
test -f vendor/autoload.php

php scripts/migrate.php

sudo systemctl reload "$PHP_FPM_SERVICE"

check_backend_health "health" "/api/v1/health"
check_backend_health "ready" "/api/v1/ready"
