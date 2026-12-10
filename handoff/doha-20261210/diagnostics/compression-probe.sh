#!/bin/bash
set -euo pipefail
awk '/^php artisan config:clear/{exit}{print}' /var/www/html/docker/uat-entrypoint.sh >/tmp/profile.sh
sh /tmp/profile.sh
apache2ctl -t
php -r '$rows=[]; for($i=0;$i<35;$i++) $rows[]=["id"=>$i,"title"=>"Synthetic listing $i","description"=>str_repeat("Doha synthetic property ",20),"image"=>"https://example.test/synthetic/image-$i.jpg"]; file_put_contents("/var/www/html/public/phase1-data.json",json_encode(["data"=>$rows]));'
cat >/var/www/html/public/phase1-compression.php <<'PHP'
<?php
header('Content-Type: application/json');
header('Cache-Control: private, no-store');
readfile(__DIR__.'/phase1-data.json');
PHP
printf 'synthetic-image-bytes' >/var/www/html/public/phase1-image.png
printf '%%PDF-1.4 synthetic-document-bytes' >/var/www/html/public/phase1-document.pdf
apache2-foreground >/tmp/apache.log 2>&1 &
parent=$!
trap 'kill "$parent" 2>/dev/null || true; wait "$parent" 2>/dev/null || true' EXIT
for attempt in $(seq 1 30); do
  if curl -fsS --max-time 1 -H 'Accept-Encoding: identity' http://127.0.0.1:10000/phase1-compression.php -o /tmp/identity; then break; fi
  sleep .2
done
curl -fsS --max-time 3 -H 'Accept-Encoding: gzip' -D /tmp/headers http://127.0.0.1:10000/phase1-compression.php -o /tmp/wire
original=$(wc -c </tmp/identity)
wire=$(wc -c </tmp/wire)
if [ "${AQER_APACHE_MAX_REQUEST_WORKERS}" = 20 ]; then
  grep -Eiq '^Content-Encoding:[[:space:]]*gzip' /tmp/headers
  grep -Eiq '^Vary:.*Accept-Encoding' /tmp/headers
  gzip -dc /tmp/wire >/tmp/decoded
  cmp /tmp/identity /tmp/decoded
  test "$wire" -lt "$((original / 3))"
else
  ! grep -Eiq '^Content-Encoding:[[:space:]]*gzip' /tmp/headers
  cmp /tmp/identity /tmp/wire
fi
curl -fsS --max-time 3 -H 'Accept-Encoding: gzip;q=0, identity' -D /tmp/no-gzip http://127.0.0.1:10000/phase1-compression.php -o /tmp/identity-zero
! grep -Eiq '^Content-Encoding:[[:space:]]*gzip' /tmp/no-gzip
cmp /tmp/identity /tmp/identity-zero
for kind in image.png document.pdf; do
  curl -fsS --max-time 3 -H 'Accept-Encoding: gzip' -D /tmp/binary-header http://127.0.0.1:10000/phase1-$kind -o /tmp/binary
  ! grep -Eiq '^Content-Encoding:[[:space:]]*gzip' /tmp/binary-header
  cmp /tmp/binary /var/www/html/public/phase1-$kind
done
count=$(grep -l '^apache2$' /proc/[0-9]*/comm 2>/dev/null | wc -l)
workers=$((count - 1))
if [ "${AQER_APACHE_MAX_REQUEST_WORKERS}" = 20 ]; then test "$workers" -eq 20; else test "$workers" -ge 3 && test "$workers" -le 6; fi
printf '{"profile":%s,"workers":%s,"raw_bytes":%s,"wire_bytes":%s,"same_decoded_json":true,"identity_supported":true,"q0_supported":true,"binary_unchanged":true,"database_used":false}\n' "$AQER_APACHE_MAX_REQUEST_WORKERS" "$workers" "$original" "$wire"
