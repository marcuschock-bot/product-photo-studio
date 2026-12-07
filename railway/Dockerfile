FROM php:8.4-apache

# Runtime tools and PHP extensions the installation needs.
RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
        git \
        unzip \
        libfreetype6-dev \
        libjpeg62-turbo-dev \
        libwebp-dev \
        libpng-dev \
        libzip-dev \
        default-mysql-client \
    ; \
    docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp; \
    docker-php-ext-install -j"$(nproc)" bcmath gd pdo_mysql zip opcache; \
    rm -rf /var/lib/apt/lists/*

# Composer from the official image.
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app

# Build from the lockfile. Patches are applied by composer-patches here.
COPY composer.json composer.lock patches.json patches.lock.json ./
COPY patches/ patches/
# drush/drush is in require (not require-dev) so the production image has it.
RUN COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --no-interaction --no-progress --optimize-autoloader

# Copy the application (scaffold files are Composer-supplied during install).
COPY . .

# Apache: serve web/ as the document root on Railway's PORT.
# Use www-data explicitly so entrypoint-created dirs are worker-writable.
ENV APACHE_DOCUMENT_ROOT=/app/web
RUN set -eux; \
    a2enmod rewrite headers; \
    sed -ri -e 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf; \
    sed -ri -e 's!/var/www/!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf; \
    chown -R www-data:www-data /app/web/sites/default

# Drupal settings and runtime entrypoint.
COPY railway/settings.railway.php /app/web/sites/default/settings.railway.php
COPY railway/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

# Writable directories are initialized at runtime on the mounted volume.
ENV RAILWAY_VOLUME_PATH=/data

EXPOSE 8080
ENTRYPOINT ["entrypoint.sh"]
