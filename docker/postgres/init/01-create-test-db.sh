#!/bin/sh
# Creates a second database for the automated tests.
#
# The Postgres image runs every script in /docker-entrypoint-initdb.d once,
# when the data volume is empty. To run it again, remove the volume:
#   docker compose down -v
#
# The tests reset their database between runs, so they get their own
# database and never wipe the application's data.

# -e: stop at the first failing command. -u: treat unset variables as errors.
set -eu

# Only create the database if the TEST_DB_DATABASE variable is set and non-empty.
if [ -n "${TEST_DB_DATABASE:-}" ]; then
    # psql flags:
    #   -v ON_ERROR_STOP=1   abort on the first SQL error
    #   -v dbname=... / owner=...   pass values in as psql variables
    # <<'SQL' ... SQL is a "heredoc": the lines up to SQL are the input.
    # Quoting 'SQL' stops the shell from expanding anything inside it.
    psql -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname "$POSTGRES_DB" \
        -v dbname="$TEST_DB_DATABASE" -v owner="$POSTGRES_USER" <<'SQL'
-- Postgres has no "CREATE DATABASE IF NOT EXISTS". Instead this SELECT builds
-- the CREATE statement as text, but only when the database doesn't exist yet.
-- \gexec then runs each row of the result as a SQL statement.
--   :'dbname'  inserts the psql variable as a quoted string literal.
--   %I in format() quotes it as an identifier, which blocks SQL injection
--      through the database name.
SELECT format('CREATE DATABASE %I OWNER %I', :'dbname', :'owner')
WHERE NOT EXISTS (SELECT 1 FROM pg_database WHERE datname = :'dbname')\gexec
SQL
fi
