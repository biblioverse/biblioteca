FROM ghcr.io/biblioverse/biblioteca-docker:3.1.1 AS base
WORKDIR /var/www/html

USER root
# Comic archives are often larger than the base image's 100M: override at run time with these variables
ENV PHP_UPLOAD_MAX_FILESIZE=1G \
    PHP_POST_MAX_SIZE=1G
RUN printf '\nupload_max_filesize = ${PHP_UPLOAD_MAX_FILESIZE}\npost_max_size = ${PHP_POST_MAX_SIZE}\n; A too large upload makes PHP print a startup warning, which breaks the response (headers already sent)\ndisplay_startup_errors = Off\n' >> /usr/local/etc/php/conf.d/biblioteca.ini
RUN mkdir -p /tmp && chown -R www-data:www-data /tmp && chmod -R 777 /tmp
RUN mkdir -p /var/run/ && chown -R www-data:www-data /var/run && chmod -R 777 /var/run
RUN mkdir -p /home/.composer && chown -R www-data:www-data /home/.composer
USER www-data

# The vendor and assets stages only produce files that are the same on every platform: they run on the platform of the
# builder, not emulated on the target's
FROM --platform=$BUILDPLATFORM ghcr.io/biblioverse/biblioteca-docker:3.1.1 AS vendor
WORKDIR /var/www/html
USER root

COPY composer.json composer.lock /var/www/html/

RUN composer install --no-interaction --no-progress --no-dev --no-scripts --optimize-autoloader

FROM vendor AS assets

COPY . /var/www/html/

# var/tailwind keeps the Tailwind binary between local builds
RUN --mount=type=cache,target=/var/www/html/var/tailwind \
    php bin/console importmap:install \
 && php bin/console tailwind:build --minify \
 && php bin/console asset-map:compile

FROM base AS prod
USER root

COPY --chown=www-data:www-data . /var/www/html/

COPY --chown=www-data:www-data --from=vendor /var/www/html/vendor /var/www/html/vendor
COPY --chown=www-data:www-data --from=assets /var/www/html/assets/vendor /var/www/html/assets/vendor
COPY --chown=www-data:www-data --from=assets /var/www/html/public/assets /var/www/html/public/assets
COPY --chown=www-data:www-data --from=assets /var/www/html/var/assets /var/www/html/var/assets

USER www-data

RUN composer install --no-interaction --no-progress --no-dev --optimize-autoloader

FROM base AS dev
USER root

RUN DEBIAN_FRONTEND=noninteractive apt-get update && apt-get install -y --no-install-recommends \
    wget \
    git \
    curl \
    sudo \
    vim-tiny

RUN /usr/local/bin/install-php-extensions xdebug

RUN printf '\n' >> /usr/local/etc/php/conf.d/biblioteca.ini \
 && cat <<EOF >> /usr/local/etc/php/conf.d/biblioteca.ini
[xdebug]
xdebug.idekey=PHPSTORM
xdebug.mode=off
xdebug.client_host=host.docker.internal
EOF
USER www-data
