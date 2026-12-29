# Extend the exact newly-built primary Laravel image, never the old PR301 image.
ARG AQARI_LARAVEL_IMAGE
FROM ${AQARI_LARAVEL_IMAGE}
ARG SOURCE
ARG LARAVEL_TREE
LABEL org.opencontainers.image.revision="${SOURCE}" aqari.laravel.source.tree="${LARAVEL_TREE}" aqari.entrypoint="android-public"
COPY --chmod=0444 path-policy.php index.php /var/www/aqari-android-api/
COPY --chmod=0444 apache.conf /etc/apache2/sites-available/000-default.conf
ENV APACHE_DOCUMENT_ROOT=/var/www/aqari-android-api
RUN php -l /var/www/aqari-android-api/path-policy.php \
    && php -l /var/www/aqari-android-api/index.php \
    && test ! -f /var/www/html/bootstrap/cache/config.php
# The public API retains its approved APP_URL; it must not inherit the website's
# HTML injection wrapper, which intentionally accepts aqariye.com only.
ENTRYPOINT ["/bin/sh", "/var/www/html/docker/uat-entrypoint.sh"]
