ARG NODE_VERSION=26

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

# We install the dependencies in a separate layer as the frontend image also needs them
FROM base AS vendor
USER root

# Copying the full context is not great for caching
# But composer install executes symfony commands that need the full context
COPY composer.json composer.lock /var/www/html/

RUN composer install --no-interaction --no-progress --no-dev --no-scripts --optimize-autoloader

FROM node:${NODE_VERSION} AS frontend

WORKDIR /var/www/html

# Needed for some symfony specific modules
COPY --from=vendor /var/www/html/vendor /var/www/html/vendor

# Only copy what is needed, improves cacheability
COPY package.json package-lock.json webpack.config.js postcss.config.js /var/www/html/
COPY assets/ /var/www/html/assets/
# Tailwind reads the classes used in the templates
COPY templates/ /var/www/html/templates/

RUN npm install
RUN npm run build

FROM base AS prod
USER root

COPY --chown=www-data:www-data . /var/www/html/

COPY --chown=www-data:www-data --from=vendor /var/www/html/vendor /var/www/html/vendor
COPY --chown=www-data:www-data --from=frontend /var/www/html/public/build /var/www/html/public/build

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
