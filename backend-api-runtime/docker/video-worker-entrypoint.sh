#!/bin/sh
set -eu

if [ "${AQER_CLOUD_EVENTS_WORKER_ONLY:-}" != true ] ||
    [ "${AQER_CLOUD_EVENTS_RECEIVE:-}" != true ] ||
    [ "${AQER_LISTING_VIDEO_WORKER_ONLY:-}" != true ] ||
    [ "${AQER_CLOUD_EVENTS_DISPATCH:-false}" != false ]; then
  echo 'Aqari video worker requires a dedicated receiver without dispatch.' >&2
  exit 1
fi

listen_port="${PORT:-8080}"
case "$listen_port" in
  ''|*[!0-9]*) echo 'Invalid worker TCP port.' >&2; exit 1 ;;
esac
sed -ri "s/^Listen [0-9]+$/Listen ${listen_port}/" /etc/apache2/ports.conf
sed -ri "s#<VirtualHost \*:[0-9]+>#<VirtualHost *:${listen_port}>#" /etc/apache2/sites-available/000-default.conf

php artisan config:clear
php artisan doha:check-database --scope=video --no-interaction
php artisan config:cache
exec apache2-foreground
