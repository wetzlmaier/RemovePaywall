FROM php:8.4-apache

RUN pecl install xdebug \
    && docker-php-ext-enable xdebug \
    && mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && printf '%s\n' \
        '[xdebug]' \
        'xdebug.mode=debug' \
        'xdebug.start_with_request=yes' \
        'xdebug.client_host=host.docker.internal' \
        'xdebug.client_port=9003' \
        'xdebug.connect_timeout_ms=200' \
        'xdebug.log_level=0' \
        > "$PHP_INI_DIR/conf.d/99-xdebug.ini" \
    && printf '%s\n' \
        'ServerTokens Prod' \
        'ServerSignature Off' \
        '<DirectoryMatch "^.*/\.">' \
        '    Require all denied' \
        '</DirectoryMatch>' \
        '<FilesMatch "^(\.|Dockerfile$|docker-compose\.ya?ml$|compose\.ya?ml$)">' \
        '    Require all denied' \
        '</FilesMatch>' \
        > /etc/apache2/conf-available/hardening.conf \
    && a2enconf hardening

WORKDIR /var/www/html
COPY index.php /var/www/html/index.php

EXPOSE 80
