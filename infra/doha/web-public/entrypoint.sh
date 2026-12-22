#!/bin/sh
set -eu
test "${APP_URL:-}" = 'https://aqariye.com'
/usr/local/bin/php /opt/aqari-beta/inject.php
cp /var/www/html/public/index.html /var/www/html/public/admin.html
exec /var/www/html/docker/uat-entrypoint.sh "$@"
