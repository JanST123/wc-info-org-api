# syntax=docker/dockerfile:1

FROM composer:2 AS composer_bin

FROM php:8.4-apache

# Install PHP extensions required by WC-Info API (MySQL, Imagick/HEIC, GD, EXIF, etc.)
COPY --from=mlocati/php-extension-installer:2 /usr/bin/install-php-extensions /usr/local/bin/
RUN install-php-extensions \
    pdo_mysql \
    gd \
    exif \
    imagick \
    intl \
    bcmath \
    zip \
    opcache

# Verify critical extensions are loaded
RUN php -m | grep -qi pdo_mysql \
    && php -m | grep -qi imagick \
    && php -m | grep -qi gd \
    && php -m | grep -qi exif \
    && php -r 'echo "Imagick HEIC formats: " . implode(",", Imagick::queryFormats("HEIC*")) . PHP_EOL;'

# Configure Apache for non-root execution on port 8080
RUN a2enmod rewrite headers deflate \
    && sed -i 's/Listen 80/Listen 8080/' /etc/apache2/ports.conf \
    && rm -f /etc/apache2/sites-enabled/000-default.conf

COPY docker/apache-vhost.conf /etc/apache2/sites-available/wcinfo.conf
RUN a2ensite wcinfo.conf
COPY docker/php.ini /usr/local/etc/php/conf.d/zz-wcinfo.ini

WORKDIR /var/www/html

# Install Composer dependencies (cached layer)
COPY --from=composer_bin /usr/bin/composer /usr/bin/composer
COPY src/composer.json src/composer.lock ./
RUN composer install \
    --no-dev \
    --no-interaction \
    --prefer-dist \
    --no-scripts \
    --no-autoloader

# Copy application source
COPY src/ ./

# Generate optimized autoloader, discover packages, and prepare writable directories
RUN mkdir -p \
        storage/framework/cache/data \
        storage/framework/sessions \
        storage/framework/views \
        storage/logs \
        bootstrap/cache \
    && GOOGLE_API_KEY=build-placeholder composer dump-autoload --optimize --no-dev --no-interaction \
    && GOOGLE_API_KEY=build-placeholder php artisan package:discover --ansi \
    && rm -f /usr/bin/composer \
    && chown -R www-data:www-data /var/www/html/storage /var/www/html/bootstrap/cache \
    && chmod -R ug+rwX /var/www/html/storage /var/www/html/bootstrap/cache

USER www-data

EXPOSE 8080

CMD ["apache2-foreground"]
