#!/usr/bin/env bash
set -euo pipefail

PORT="${PORT:-8080}"
sed -i "s/Listen 80/Listen ${PORT}/g" /etc/apache2/ports.conf
sed -i "s/<VirtualHost \*:80>/<VirtualHost *:${PORT}>/g" /etc/apache2/sites-available/000-default.conf

mkdir -p /var/www/html/storage/app/private/attachments \
         /var/www/html/storage/framework/cache/data \
         /var/www/html/storage/framework/sessions \
         /var/www/html/storage/framework/views \
         /var/www/html/storage/logs
chown -R www-data:www-data /var/www/html/storage /var/www/html/bootstrap/cache

if [ -n "${APP_KEY:-}" ] && [ -n "${DB_HOST:-}" ]; then
  php artisan migrate --force
  php artisan config:cache
  php artisan route:cache
  php artisan view:cache
fi

exec apache2-foreground
