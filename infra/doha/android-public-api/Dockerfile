# Existing tested Laravel runtime, including PR301 and the accepted FCM repair.
FROM me-central1-docker.pkg.dev/aqer-yemen/aqer-containers/aqari-email301@sha256:8985793b40a7cf4b15844bff9732fa35ddf66d4257c344756ac0ae996354322e
COPY --chmod=0444 path-policy.php index.php /var/www/aqari-android-api/
COPY --chmod=0444 apache.conf /etc/apache2/sites-available/000-default.conf
ENV APACHE_DOCUMENT_ROOT=/var/www/aqari-android-api
RUN php -l /var/www/aqari-android-api/path-policy.php \
    && php -l /var/www/aqari-android-api/index.php \
    && test ! -f /var/www/html/bootstrap/cache/config.php
