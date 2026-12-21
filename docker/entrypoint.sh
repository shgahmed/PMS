#!/bin/sh
set -e

cd /var/www/html

if [ -z "$APP_KEY" ]; then
    echo "APP_KEY is not set."
    exit 1
fi

mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs storage/app/public storage/app/private bootstrap/cache

# A Render persistent disk mounted at /var/data keeps the database and uploaded files.
if [ -d /var/data ]; then
    mkdir -p /var/data/storage/app/public /var/data/storage/app/private
    if [ ! -L storage/app ]; then
        cp -an storage/app/. /var/data/storage/app/ 2>/dev/null || true
        rm -rf storage/app
        ln -s /var/data/storage/app storage/app
    fi
    if [ "${DB_CONNECTION:-sqlite}" = "sqlite" ] && [ -z "${DB_DATABASE:-}" ]; then
        export DB_DATABASE=/var/data/database.sqlite
    fi
fi

if [ "${DB_CONNECTION:-sqlite}" = "sqlite" ]; then
    DB_FILE="${DB_DATABASE:-/var/www/html/database/database.sqlite}"
    mkdir -p "$(dirname "$DB_FILE")"
    touch "$DB_FILE"
fi

chown -R www-data:www-data storage bootstrap/cache database
if [ -n "${DB_DATABASE:-}" ] && [ -f "$DB_DATABASE" ]; then
    chown www-data:www-data "$DB_DATABASE" "$(dirname "$DB_DATABASE")"
fi

php artisan migrate --force
php artisan db:seed --force
php artisan storage:link || true
php artisan config:cache
php artisan route:cache
php artisan view:cache

PORT="${PORT:-80}"
sed -ri "s/^Listen .*/Listen ${PORT}/" /etc/apache2/ports.conf
sed -ri "s/<VirtualHost \*:[0-9]+>/<VirtualHost *:${PORT}>/" /etc/apache2/sites-available/000-default.conf

exec "$@"
