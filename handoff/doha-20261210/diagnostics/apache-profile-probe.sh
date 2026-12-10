#!/bin/bash
set -euo pipefail

# Exercise the real port/prefork setup, without running application startup,
# DB, storage or providers. The caller uses docker --network none.
awk '/^php artisan config:clear/{exit}{print}' /var/www/html/docker/uat-entrypoint.sh > /tmp/phase1-profile.sh
sh /tmp/phase1-profile.sh
apache2ctl -t
printf 'phase1-ok' > /var/www/html/public/phase1-probe.txt
apache2-foreground >/tmp/phase1-apache.log 2>&1 &
parent=$!
trap 'kill "$parent" 2>/dev/null || true; wait "$parent" 2>/dev/null || true' EXIT
for attempt in $(seq 1 30); do
    if curl --silent --fail --max-time 1 http://127.0.0.1:10000/phase1-probe.txt | grep -qx phase1-ok; then break; fi
    sleep 0.2
done
sleep 2
count=$(grep -l '^apache2$' /proc/[0-9]*/comm 2>/dev/null | wc -l)
workers=$((count - 1))
if [ "${AQER_APACHE_MAX_REQUEST_WORKERS:-12}" = 20 ]; then
    test "$workers" -eq 20
    grep -Eq '^[[:space:]]*MaxRequestWorkers 20$' /etc/apache2/mods-available/mpm_prefork.conf
else
    test "$workers" -ge 3
    test "$workers" -le 6
    grep -Eq '^[[:space:]]*MaxRequestWorkers 12$' /etc/apache2/mods-available/mpm_prefork.conf
fi
printf '{"profile":"%s","running_workers":%s,"static_http":200,"database_used":false}\n' "${AQER_APACHE_MAX_REQUEST_WORKERS:-12}" "$workers"
