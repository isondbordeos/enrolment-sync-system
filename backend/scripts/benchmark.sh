#!/usr/bin/env bash
#
# Benchmark the importer on a large generated file, under the same
# memory_limit as production (128M).
#
#   docker compose exec backend scripts/benchmark.sh            # 200,000 rows
#   docker compose exec backend scripts/benchmark.sh 500000     # any size
#
# It runs against the TEST database (app_test), which it wipes first, so
# your development data is never touched.
#
# Steps, each timed with its peak memory:
#   1. dry run            preview only, nothing written
#   2. apply              first real import: everything is "create"
#   3. apply again        same file: everything "unchanged" (idempotency)
#   4. apply changed file a later export with 10% of rows changed: "update"

# Stop at the first failing command (-e), treat unset variables as errors
# (-u), and make a pipeline fail if any part of it fails (pipefail).
set -euo pipefail

ROWS="${1:-200000}"
# Run from the backend folder, wherever the script is called from.
cd "$(dirname "$0")/.."

# Point every command below at the test database. Real environment
# variables take precedence over .env, so this is enough.
export DB_DATABASE="${TEST_DB_DATABASE:-app_test}"

WORK="$(mktemp -d)"
# "trap ... EXIT" runs the cleanup when the script ends, even on failure.
trap 'rm -rf "$WORK"' EXIT

echo "Generating ${ROWS} rows..."
php scripts/generate-enrolments.php --rows="$ROWS" --out="$WORK/v1.csv"
php scripts/generate-enrolments.php --rows="$ROWS" --changed=10 --out="$WORK/v2.csv"
echo "File size: $(du -h "$WORK/v1.csv" | cut -f1)"

echo "Resetting the ${DB_DATABASE} database..."
php artisan db:wipe --force > /dev/null
php bin/sync create-schema > /dev/null

# run LABEL ARGS...: run one import, then print its time, peak memory and summary.
run() {
    local label="$1"
    shift
    local start end
    start=$(date +%s.%N) # Seconds since 1970, with nanoseconds.

    # Of the text output (one line per row), keep only the last line: the
    # summary. stderr (peak memory, and any error) goes to a file to read back.
    local summary
    summary=$(php -d memory_limit=128M -d auto_prepend_file=scripts/report-peak-memory.php \
        bin/sync import "$@" --format=text 2> "$WORK/stderr" | tail -1)

    end=$(date +%s.%N)
    # awk does the decimal subtraction (bash arithmetic is whole numbers only).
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
