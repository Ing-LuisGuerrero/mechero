#!/bin/sh
set -eu

# The runner outlives the web server, including when Playwright stops it by signal.
database_dir=$(mktemp -d)
trap 'rm -rf "$database_dir"' EXIT
export MECHERO_BROWSER_DATABASE="$database_dir/catalog.sqlite"
export SERVICE_PIN_KEYS="$(openssl rand -base64 32)"
touch "$MECHERO_BROWSER_DATABASE"
openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -days 1 \
    -subj /CN=localhost -addext 'subjectAltName=DNS:localhost' \
    -keyout "$database_dir/key.pem" -out "$database_dir/cert.pem"
playwright test --config tests/Browser/playwright.config.ts "$@" || {
    status=$?
    # Playwright clears test-results on the next run. Keep the latest failure per test.
    for trace in test-results/*/trace.zip; do
        [ -f "$trace" ] || continue
        archive="storage/logs/playwright/$(basename "$(dirname "$trace")")"
        mkdir -p "$archive"
        cp "$trace" "$archive/trace.zip"
        echo "Saved trace: $archive/trace.zip"
    done
    exit "$status"
}
