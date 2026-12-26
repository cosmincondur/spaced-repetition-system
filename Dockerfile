FROM node:24-bookworm-slim AS frontend
WORKDIR /build
COPY package*.json ./
RUN npm ci --no-audit --no-fund
COPY styles styles
COPY templates templates
RUN npm run build

FROM dunglas/frankenphp:1.14.2-php8.6-trixie AS base
WORKDIR /app
RUN install-php-extensions pdo_pgsql intl mbstring zip
COPY --from=composer:2.11.4 /usr/bin/composer /usr/bin/composer
ENV COMPOSER_ALLOW_SUPERUSER=1 APP_ENV=prod
COPY composer.* ./
RUN composer install --no-dev --no-progress --no-interaction --no-scripts --no-autoloader
COPY . .
COPY --from=frontend /build/assets/vendor assets/vendor
COPY Caddyfile /etc/frankenphp/Caddyfile

FROM base AS test
ENV APP_ENV=test
RUN composer install --no-progress --no-interaction --no-scripts
CMD ["php", "vendor/bin/phpunit"]

FROM base AS production
COPY config/php.ini /usr/local/etc/php/conf.d/zz-recall.ini
RUN cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && composer dump-autoload --classmap-authoritative --no-dev \
    && php bin/console asset-map:compile \
    && mkdir -p var/sessions/prod /data /config && chmod -R a+rX /app \
    && chmod 700 var/sessions/prod && chown -R www-data:www-data var /data /config
USER www-data
EXPOSE 8080
CMD ["sh", "-ec", "php bin/console doctrine:migrations:migrate --no-interaction && exec frankenphp run --config /etc/frankenphp/Caddyfile"]
