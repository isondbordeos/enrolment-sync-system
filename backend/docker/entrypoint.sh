#!/bin/sh
# Runs every time the backend container starts, before the main command.
# It prepares the app, then hands over to the command from the Dockerfile's
# CMD (or whatever `docker compose run backend ...` passes).

# Stop at the first command that fails.
set -e
cd /var/www/html

# First run on a fresh clone: create .env, install packages, make an app key.
# "[ test ] || command" runs the command only when the test fails.
[ -f .env ] || cp .env.example .env
[ -f vendor/autoload.php ] || composer install --no-interaction --prefer-dist
grep -q '^APP_KEY=base64' .env || php artisan key:generate --force

# Apply database migrations. --force allows this outside the "local" environment.
php artisan migrate --force

# Replace this shell with the real command ("$@" = all arguments passed in),
# so that command receives Docker's stop signals directly.
exec "$@"
