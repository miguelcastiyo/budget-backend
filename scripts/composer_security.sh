#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/.."

usage() {
  echo "Usage: bash scripts/composer_security.sh check | update vendor/package [...]" >&2
  exit 2
}

case "${1:-}" in
  check)
    [[ $# -eq 1 ]] || usage
    ;;
  update)
    [[ $# -ge 2 ]] || usage
    shift
    composer update --with-dependencies --minimal-changes --no-interaction --prefer-dist -- "$@"
    composer check-platform-reqs --no-dev
    ;;
  *)
    usage
    ;;
esac

composer audit --locked --no-dev --no-interaction
