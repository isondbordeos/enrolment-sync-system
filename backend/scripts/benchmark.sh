#!/usr/bin/env bash
set -euo pipefail

ROWS="${1:-200000}"
cd "$(dirname "$0")/.."

export DB_DATABASE="${TEST_DB_DATABASE:-app_test}"

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT

echo "Generating ${ROWS} rows..."
php scripts/generate-enrolments.php --rows="$ROWS" --out="$WORK/v1.csv"
php scripts/generate-enrolments.php --rows="$ROWS" --changed=10 --out="$WORK/v2.csv"
echo "File size: $(du -h "$WORK/v1.csv" | cut -f1)"

echo "Resetting the ${DB_DATABASE} database..."
php artisan db:wipe --force > /dev/null
php bin/sync create-schema > /dev/null

run() {
    local label="$1"
    shift
    local start end
    start=$(date +%s.%N)

    local summary
    summary=$(php -d memory_limit=128M -d auto_prepend_file=scripts/report-peak-memory.php \
        bin/sync import "$@" --format=text 2> "$WORK/stderr" | tail -1)

    end=$(date +%s.%N)
    printf '%-20s %7.1fs   peak %s MB\n' "$label" \
        "$(awk "BEGIN { print $end - $start }")" \
        "$(grep -o 'peak_memory_mb=[0-9.]*' "$WORK/stderr" | cut -d= -f2)"
    echo "    ${summary}"
}

echo
run "dry run"            --file="$WORK/v1.csv" --dry-run
run "apply"              --file="$WORK/v1.csv"
run "apply again"        --file="$WORK/v1.csv"
run "apply changed file" --file="$WORK/v2.csv"
