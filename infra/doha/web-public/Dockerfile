ARG BASE=me-central1-docker.pkg.dev/aqer-yemen/aqer-containers/aqari-protected-beta-site@sha256:04883756be380b895f2f110c2b026d8c926a388d7e2f0305f0ba971016c5640b
FROM ${BASE} AS tests
ENV APP_ENV=testing APP_DEBUG=false DB_URL="" DATABASE_URL="" DB_CONNECTION=sqlite DB_DATABASE=:memory: CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync MAIL_MAILER=array GEMINI_ENABLED=false GEMINI_API_KEY="" AQER_CLOUD_EVENTS_DISPATCH=false PUSH_NOTIFICATIONS_ENABLED=false
WORKDIR /var/www/html
COPY backend-api-runtime/ ./
RUN rm -rf vendor && rm -f bootstrap/cache/*.php \
    && printf 'APP_ENV=testing\nAPP_KEY=base64:eHh4eHh4eHh4eHh4eHh4eHh4eHh4eHh4eHh4eHh4eHg=\n' > .env \
    && composer install --no-interaction --prefer-dist --no-progress \
    && php -r 'exit(extension_loaded("pdo_sqlite") ? 0 : 1);'

FROM tests AS production-dependencies
RUN composer install --no-dev --no-scripts --no-interaction --prefer-dist --no-progress --optimize-autoloader

FROM ${BASE} AS runtime
ARG SOURCE
ARG WEB_TREE
ARG LARAVEL_TREE
LABEL org.opencontainers.image.revision="${SOURCE}" aqari.web.source.tree="${WEB_TREE}" aqari.laravel.source.tree="${LARAVEL_TREE}" aqari.laravel.source.tree="${LARAVEL_TREE}"
WORKDIR /var/www/html
RUN rm -rf vendor && rm -f bootstrap/cache/*.php
COPY --from=production-dependencies /var/www/html/vendor ./vendor
COPY backend-api-runtime/app/ ./app/
COPY backend-api-runtime/bootstrap/app.php ./bootstrap/app.php
COPY backend-api-runtime/config/ ./config/
COPY backend-api-runtime/database/ ./database/
COPY backend-api-runtime/routes/ ./routes/
COPY backend-api-runtime/resources/ ./resources/
COPY backend-api-runtime/composer.json backend-api-runtime/composer.lock ./
COPY backend-api-runtime/public/infrastructure-invitation.html backend-api-runtime/public/infrastructure-invitation.js ./public/
COPY web/aqer-yemen/dist/ ./public/
COPY --chmod=0444 index.template.html /opt/aqari-beta/index.template.html
COPY --chmod=0444 infra/doha/web-public/runtime.js ./public/aqari-beta-runtime.js
COPY --chmod=0555 infra/doha/web-public/entrypoint.sh /opt/aqari-public/entrypoint.sh
RUN find public -type d -exec chmod 0755 {} + \
    && find public -type f -exec chmod 0644 {} + \
    && php -r '$s=file_get_contents("/opt/aqari-beta/index.template.html"); exit(str_contains($s, "<title>".hex2bin("d8b9d982d8a7d8b1d98a")."</title>") ? 0 : 1);' \
    && php -r 'exit(str_contains(file_get_contents("/opt/aqari-public/entrypoint.sh"), "\r") ? 1 : 0);' \
    && apache2ctl -t && php -l /opt/aqari-beta/inject.php && sh -n /opt/aqari-public/entrypoint.sh
ENTRYPOINT ["/bin/sh", "/opt/aqari-public/entrypoint.sh"]
