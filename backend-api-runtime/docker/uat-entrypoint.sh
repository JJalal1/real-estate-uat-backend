#!/bin/sh
set -eu

if [ -n "${AQER_IOS_UAT_SUPABASE_PROJECT_REF:-}" ]; then
  php "$(dirname "$0")/verify-ios-uat.php"
fi

listen_port="${PORT:-10000}"
case "$listen_port" in
  ''|*[!0-9]*)
    echo "PORT must be a numeric TCP port." >&2
    exit 1
    ;;
esac
sed -ri "s/^Listen [0-9]+$/Listen ${listen_port}/" /etc/apache2/ports.conf
sed -ri "s#<VirtualHost \*:[0-9]+>#<VirtualHost *:${listen_port}>#" /etc/apache2/sites-available/000-default.conf

# Cloud Run routes up to 20 concurrent requests to the Doha acceptance
# container. The Render image keeps its 12-worker PostgreSQL pooler limit.
case "${AQER_APACHE_MAX_REQUEST_WORKERS:-12}" in
  12) ;;
  20)
    if [ -z "${K_SERVICE:-}" ]; then
      echo 'The 20-worker Apache profile requires Cloud Run.' >&2
      exit 1
    fi
    sed -ri 's/^([[:space:]]*MaxRequestWorkers)[[:space:]]+[0-9]+$/\1 20/' /etc/apache2/mods-available/mpm_prefork.conf
    # Keep the accepted 20-process capacity warm inside an active container.
    # The Render defaults (start 3, spare 3..6, max 12) stay unchanged.
    sed -ri 's/^([[:space:]]*StartServers)[[:space:]]+[0-9]+$/\1 20/; s/^([[:space:]]*MaxSpareServers)[[:space:]]+[0-9]+$/\1 20/' /etc/apache2/mods-available/mpm_prefork.conf
    # JSON discovery responses were sent uncompressed even when the client
    # accepted gzip. Enable MIME-based output compression in Cloud Run only.
    # This negotiates Accept-Encoding and leaves image/PDF bytes unchanged.
    a2enmod deflate filter >/dev/null
    cat > /etc/apache2/conf-enabled/aqer-json-compression.conf <<'APACHE'
AddOutputFilterByType DEFLATE application/json
DeflateCompressionLevel 4
APACHE
    ;;
  *)
    echo 'AQER_APACHE_MAX_REQUEST_WORKERS must be 12 or 20.' >&2
    exit 1
    ;;
esac

php artisan config:clear

# Serving a production revision must not seed demo data, run migrations,
# clear shared cache state, or start a second copy of scheduled jobs.
if [ -n "${K_SERVICE:-}" ] && [ "${APP_ENV:-}" = "production" ]; then
  php artisan cloud:check --production --skip-storage-probe
  php artisan config:cache
  exec apache2-foreground
fi

# Verify HTTPS, PostgreSQL/PostGIS, Storage configuration, and UAT guards.
# A synthetic Storage write/read/delete is opt-in so routine cold starts do
# not create remote objects.
if [ "${UAT_CLOUD_STORAGE_PROBE_ON_STARTUP:-false}" = "true" ]; then
  php artisan uat:cloud-check
else
  php artisan uat:cloud-check --skip-storage-probe
fi

# Opt-in synthetic storage canary for the new video protocol. It never reads
# real listings and is off by default. If enabled, a failed range/download
# causes this UAT deployment to fail closed rather than open broken playback.
if [ "${UAT_VIDEO_STORAGE_PROBE_ON_STARTUP:-false}" = "true" ]; then
  php artisan uat:video-storage-probe
fi

# One-shot opt-in signed TUS protocol canary for synthetic private bytes only.
# Does not require a schema migration or activate listing resumable uploads.
if [ "${UAT_IMAGE_TUS_PROBE_ON_STARTUP:-false}" = "true" ]; then
  php artisan uat:signed-tus-storage-probe
fi

if [ "${UAT_RUN_MIGRATIONS:-false}" = "true" ]; then
  php artisan migrate --force
fi

# Cloud Run revisions share their cache and scale independently.
if [ -z "${K_SERVICE:-}" ]; then
  php artisan cache:clear || true
fi

# Safe, idempotent UAT-only test accounts and published demo properties.
if [ "${UAT_DEMO_SEED_ENABLED:-false}" = "true" ]; then
  case "${APP_ENV:-production}" in
    uat|staging)
      php artisan db:seed --class=UatDemoSeeder --force
      ;;
  esac
fi

# Separate, opt-in additive city fixtures; never rerun the historical cleanup.
if [ "${UAT_CITY_DEMO_SEED_ENABLED:-false}" = "true" ]; then
  php artisan db:seed --class=UatCityDemoSeeder --force
fi

case "${APP_ENV:-production}" in
  uat|staging)
    if [ "${UAT_AI_PROBE_ON_STARTUP:-false}" = "true" ]; then
      if ! php artisan uat:ai-check; then
        echo "AI provider is unavailable; manual marketplace workflows remain ready."
      fi
      if ! php artisan uat:listing-ai-check; then
        echo "Synthetic listing AI probe did not pass; inspect its sanitized diagnostic."
      fi
    fi
    ;;
esac

php artisan config:cache
# Explicit one-shot acceptance on the current UAT only. The command rejects
# Production/foreign Storage/foreign origins and persists a DB audit marker
# before creating any fixture, so Free-service wakes never replay the run.
# It uses ordinary HTTP routes and revokes every generated short-lived token.
if [ "${UAT_EXECUTIVE_JOURNEY_RUN:-}" = "2026-10-26-109-v5" ]; then
  (
    ready=false
    for attempt in $(seq 1 60); do
      if curl --silent --fail --max-time 1 "http://127.0.0.1:${listen_port}/up" >/dev/null; then
        ready=true
        break
      fi
      sleep 1
    done
    if [ "$ready" = "true" ]; then
      # Finish the bounded regression before owner fixtures, avoiding concurrent
      # image encoders/OTP throttles on the shared Free UAT service.
      if php artisan uat:role-journeys --run="$UAT_EXECUTIVE_JOURNEY_RUN" --base-url="http://127.0.0.1:${listen_port}"; then
        if [ "${UAT_OWNER_ACCEPTANCE_RUN:-}" = "2026-10-26-owner-v2" ]; then
          php artisan uat:owner-acceptance-preflight --run="$UAT_OWNER_ACCEPTANCE_RUN" --base-url="http://127.0.0.1:${listen_port}"
        fi
      else
        echo 'AQER_UAT_ROLE_JOURNEYS execution-failed; owner preparation not started'
      fi
    else
      echo 'AQER_UAT_ROLE_JOURNEYS readiness-failed; no fixtures created'
    fi
  ) &
fi

# Approved additive batch: background execution keeps health checks available.
# The UAT/project/origin guards, DB advisory lock and durable marker prevent replay.
if [ "${UAT_PHASE04_REGIONAL_FIXTURES_RUN:-}" = "20261117-regional-v1" ]; then
  (php artisan db:seed --class=UatPhase04RegionalSeeder --force || echo 'AQER_PHASE04_REGIONAL: failed; inspect sanitized fixture diagnostics.') &
fi

# Run the in-app deal and receivable reminders during uptime. The request middleware
# processes anything that became due while the free service was asleep.
# Cloud Run schedules maintenance outside request-serving instances.
case "${APP_ENV:-production}:${K_SERVICE:-}" in
  uat:|staging:)
    (
      next_draft_cleanup=0
      while :; do
        current_time=$(date +%s)
        if [ "$current_time" -ge "$next_draft_cleanup" ]; then
          php artisan listings:expire-drafts --quiet --no-interaction ||
            echo 'Expired draft cleanup will retry.'
          next_draft_cleanup=$((current_time + 3600))
        fi
        php artisan broker:remind-pending-deal-prices --quiet --no-interaction ||
          echo 'The in-app deal reminder sweep failed.'
        php artisan finance:remind-outstanding --quiet --no-interaction ||
          echo 'The in-app receivable reminder sweep failed.'
        sleep 60
      done
    ) &
    ;;
esac

exec apache2-foreground
