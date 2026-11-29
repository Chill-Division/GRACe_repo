ARG BUILD_FROM=ghcr.io/home-assistant/base:latest
FROM $BUILD_FROM

WORKDIR /data

# Home Assistant moves its base image to newer Alpine releases over time, and
# Alpine drops older PHP (8.2 went in Alpine 3.23). So rather than ask for one
# PHP and fail to build on someone's Home Assistant once it's gone, this takes
# the first of PHP_VERSIONS the Alpine has: 8.4, then 8.3, then 8.5. It
# writes the one it got to /etc/grace-php and links it as /usr/local/bin/php
# (the command line, for the report reminder check in
# etc/services.d/report-reminders) and /usr/local/sbin/php-fpm (which serves
# the pages, with /etc/grace/php-fpm.conf). CI builds the image with each one.
#
# GRACe needs only pdo, pdo_sqlite and session on top of PHP's core, and the
# image loads nothing else.
ARG PHP_VERSIONS="84 83 85"
RUN set -eu; \
    apk -U upgrade; \
    apk add --no-cache curl nginx sqlite; \
    for v in $PHP_VERSIONS; do \
        if apk add --no-cache "php$v" "php$v-fpm" "php$v-pdo" "php$v-pdo_sqlite" "php$v-session"; then \
            echo "php$v" > /etc/grace-php; \
            break; \
        fi; \
    done; \
    test -s /etc/grace-php || { echo "This Alpine has none of PHP $PHP_VERSIONS" >&2; exit 1; }; \
    php="$(cat /etc/grace-php)"; \
    mkdir -p /usr/local/bin /usr/local/sbin; \
    ln -sf "/usr/bin/$php" /usr/local/bin/php; \
    ln -sf "/usr/sbin/php-fpm${php#php}" /usr/local/sbin/php-fpm; \
    addgroup -S php; \
    adduser -S -G php php; \
    rm -rf /var/cache/apk/* /etc/nginx/http.d/* "/etc/$php/conf.d"/* "/etc/$php/php-fpm.d"/*; \
    printf 'extension=%s\n' pdo.so pdo_sqlite.so > "/etc/$php/conf.d/20-pdo.ini"; \
    printf 'extension=%s\n' session.so > "/etc/$php/conf.d/21-session.ini"

COPY files/general /
# The changelog, for the "What's new" pop-up after an update (whats_new_lib.php)
COPY CHANGELOG.md /www/CHANGELOG.md
RUN chown php:nginx /www/public/grace.db

ENTRYPOINT ["/init"]
