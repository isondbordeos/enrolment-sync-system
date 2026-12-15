# Image for the Laravel backend: the HTTP API and the bin/sync CLI.

# Start from the official PHP 8.4 command-line image (the brief requires 8.4).
FROM php:8.4-cli

# System packages and PHP extensions:
#   libpq-dev + pdo_pgsql  let PHP talk to PostgreSQL
#   libzip-dev + zip, git, unzip  are used by Composer to install packages
#   libicu-dev + intl  Unicode support; the importer uses its Normalizer
#                      class to put names into one canonical form (NFC)
# Removing the apt lists afterwards keeps the image smaller.
RUN apt-get update && apt-get install -y --no-install-recommends git unzip libzip-dev libpq-dev libicu-dev \
    && docker-php-ext-install pdo_pgsql zip intl \
    && rm -rf /var/lib/apt/lists/*

# Copy the Composer binary in from the official Composer image.
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
# Composer's cache must be writable by the non-root user the container runs as.
ENV COMPOSER_HOME=/tmp/composer

# Our PHP settings (memory limit, upload size). PHP loads every .ini file in
# conf.d in alphabetical order; the "zz-" prefix makes ours load last, so it wins.
COPY docker/php.ini /usr/local/etc/php/conf.d/zz-app.ini

WORKDIR /var/www/html
COPY . .

# The entrypoint prepares the app (.env, dependencies, migrations) on each start.
COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

EXPOSE 8000
ENTRYPOINT ["entrypoint.sh"]
# The default command, passed to the entrypoint as "$@": Laravel's
# development web server, listening on all interfaces so Docker can publish it.
CMD ["php", "artisan", "serve", "--host=0.0.0.0", "--port=8000"]
