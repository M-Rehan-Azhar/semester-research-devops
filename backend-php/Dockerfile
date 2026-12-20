# ---- Stage 1: Composer dependencies + optimised autoloader ------------------
FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --no-scripts --no-autoloader \
        --prefer-dist --ignore-platform-reqs
COPY src/ src/
RUN composer dump-autoload --no-dev --classmap-authoritative --no-interaction

# ---- Stage 2: PHP 8.4 + Apache runtime ----------------------------------------
FROM php:8.4-apache

# pdo_sqlite, mbstring and json ship with the official image.
RUN a2enmod rewrite headers \
    && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && printf 'expose_php = Off\nserialize_precision = -1\n' > "$PHP_INI_DIR/conf.d/zz-app.ini"
COPY docker/apache.conf /etc/apache2/sites-available/000-default.conf

WORKDIR /var/www/html
COPY --from=vendor /app/vendor ./vendor
COPY public/ public/
COPY src/ src/
# Model card (schema, calibration, thresholds) and the catalog come from the
# build contexts "models" and "dataset" (see compose.yaml additional_contexts).
COPY --from=models model_card.json /var/www/models/model_card.json
COPY --from=dataset catalog_posts.csv /var/www/dataset/catalog_posts.csv
RUN mkdir -p var && chown -R www-data:www-data var

ENV APP_ENV=production \
    MODEL_CARD_PATH=/var/www/models/model_card.json \
    CATALOG_PATH=/var/www/dataset/catalog_posts.csv \
    DB_PATH=/var/www/html/var/app.sqlite \
    ML_SERVICE_URL=http://ml-service:5001

EXPOSE 80
HEALTHCHECK --interval=10s --timeout=3s --start-period=15s --retries=5 \
  CMD php -r 'exit(@file_get_contents("http://127.0.0.1/health") === false ? 1 : 0);'
