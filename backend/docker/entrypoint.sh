#!/bin/sh
set -e
cd /var/www/html

# First run on a fresh clone: create .env, install packages, make an app key
[ -f .env ] || cp .env.example .env
[ -f vendor/autoload.php ] || composer install --no-interaction --prefer-dist
grep -q '^APP_KEY=base64' .env || php artisan key:generate --force

php artisan migrate --force

exec "$@"