# The image a pipeline job runs in: one PHP version with the extensions Laravel
# applications use, Composer, Node and Git. Hub builds it by itself the first
# time a .hub.yml asks for a PHP version; to build it beforehand:
#
#   php artisan hub:runner-image 8.4        (or: sudo hub-admin pipelines build 8.4)
#
# To add what your projects need, change this file and build again, or point
# HUB_PIPELINES_IMAGE at an image of your own (%s is the PHP version).
#
# Jobs run as "runner", an ordinary user: /workspace holds the files of the
# commit and /cache the caches of Composer and npm, both in Docker volumes.

ARG PHP_VERSION=8.4
ARG NODE_VERSION=22

FROM node:${NODE_VERSION}-bookworm-slim AS node
FROM composer:2 AS composer
FROM mlocati/php-extension-installer:latest AS extensions

FROM php:${PHP_VERSION}-cli-bookworm

COPY --from=extensions /usr/bin/install-php-extensions /usr/local/bin/install-php-extensions

RUN apt-get update \
    && apt-get install -y --no-install-recommends ca-certificates curl git openssh-client unzip zip \
    && install-php-extensions bcmath exif gd intl pcntl pcov pdo_mysql pdo_pgsql redis sockets zip \
    && rm -rf /var/lib/apt/lists/* /tmp/* \
    && { echo 'memory_limit = 2G'; echo 'error_reporting = E_ALL'; echo 'display_errors = stderr'; } > /usr/local/etc/php/conf.d/zz-hub.ini

COPY --from=composer /usr/bin/composer /usr/local/bin/composer
COPY --from=node /usr/local/bin/node /usr/local/bin/node
COPY --from=node /usr/local/lib/node_modules /usr/local/lib/node_modules
RUN ln -s ../lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm \
    && ln -s ../lib/node_modules/npm/bin/npx-cli.js /usr/local/bin/npx

RUN useradd --create-home --uid 1000 --shell /bin/sh runner \
    && mkdir -p /workspace /cache \
    && chown runner:runner /workspace /cache

USER runner
WORKDIR /workspace

CMD ["sh"]
