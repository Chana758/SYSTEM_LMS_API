# The LMS API as one container, for the demo on Render
FROM php:8.4-apache

# 1. Tools and PHP extensions that Laravel and the packages need
RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev libzip-dev libpng-dev libjpeg62-turbo-dev libfreetype6-dev unzip \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install pdo_pgsql gd zip opcache \
    && a2enmod rewrite \
    && rm -rf /var/lib/apt/lists/*

# 2. Composer and the server settings
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY deploy/render/apache.conf /etc/apache2/sites-available/000-default.conf
COPY deploy/render/php.ini /usr/local/etc/php/conf.d/zz-lms.ini

WORKDIR /var/www/html

# 3. Packages first: downloaded again only when composer.lock changes
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --no-interaction --prefer-dist

# 4. The code
COPY . .
RUN mkdir -p storage/app/public storage/logs storage/framework/cache/data storage/framework/sessions storage/framework/views bootstrap/cache \
    && composer dump-autoload --no-dev --optimize \
    && chown -R www-data:www-data storage bootstrap/cache

# 5. Runs every time the server starts
CMD ["bash", "deploy/render/start.sh"]