#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")"
project="mirza-fixture-$$-$RANDOM"
compose() { docker compose -p "$project" -f compose.yml "$@"; }
trap 'compose down --volumes --rmi local' EXIT
log=$(mktemp)
compose build test
compose up -d --wait db
compose run --rm --no-deps test >"$log" 2>&1 || {
    cat "$log"
    tail -n 16 "$log" | while IFS= read -r line; do echo "::error::$line"; done
    exit 1
}
cat "$log"
grep -q '^PASS remove subscription' "$log"
