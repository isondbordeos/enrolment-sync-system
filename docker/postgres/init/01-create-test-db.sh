#!/bin/sh
# Runs once, when the data volume is first initialised.
# Creates a second database so the test suite never touches app data.
set -eu

if [ -n "${TEST_DB_DATABASE:-}" ]; then
    psql -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname "$POSTGRES_DB" \
        -v dbname="$TEST_DB_DATABASE" -v owner="$POSTGRES_USER" <<'SQL'
SELECT format('CREATE DATABASE %I OWNER %I', :'dbname', :'owner')
WHERE NOT EXISTS (SELECT 1 FROM pg_database WHERE datname = :'dbname')\gexec
SQL
fi
