# ---- Stage 1: PHP libraries (Google Cloud Storage client) ----
FROM composer:2 AS vendor
WORKDIR /build
COPY composer.json .
RUN composer install --no-dev --no-interaction --no-progress --ignore-platform-reqs

# ---- Stage 2: build the PostgreSQL extension (needs compilers + dev headers) ----
FROM php:8.3-apache AS build
RUN apt-get update && apt-get install -y --no-install-recommends libpq-dev \
    && docker-php-ext-install pdo_pgsql

# ---- Stage 3: runtime image (no compilers, no Composer) ----
FROM php:8.3-apache
RUN apt-get update && apt-get install -y --no-install-recommends libpq5 \
    && rm -rf /var/lib/apt/lists/*
COPY --from=build /usr/local/lib/php/extensions/ /usr/local/lib/php/extensions/
COPY --from=build /usr/local/etc/php/conf.d/docker-php-ext-pdo_pgsql.ini /usr/local/etc/php/conf.d/
COPY --from=vendor /build/vendor /var/www/vendor
# Non-root users can't bind port 80, so Apache listens on 8080 (also what Cloud Run expects)
RUN printf "upload_max_filesize=20M\npost_max_size=25M\ndate.timezone=America/New_York\n" > /usr/local/etc/php/conf.d/app.ini \
    && sed -i 's/Listen 80/Listen 8080/' /etc/apache2/ports.conf \
    && sed -i 's/:80>/:8080>/' /etc/apache2/sites-available/000-default.conf
COPY --chown=www-data:www-data src/ /var/www/html/
RUN mkdir -p /var/www/html/storage/uploads && chown -R www-data:www-data /var/www/html/storage
USER www-data
EXPOSE 8080