FROM php:8.4-fpm

RUN apt-get update && apt-get install -y \
    git unzip curl zip \
    libzip-dev libpng-dev libonig-dev libxml2-dev \
    && docker-php-ext-install pdo_mysql mbstring zip bcmath gd

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY docker/php/opcache.ini /usr/local/etc/php/conf.d/opcache.ini
# PHP-FPM pool limits (pm.max_children from PHP_FPM_MAX_CHILDREN, default 5; pm.max_requests 500)
COPY docker/php/zz-gfs-pool.conf /usr/local/etc/php-fpm.d/zz-gfs-pool.conf

WORKDIR /var/www/html

# .dockerignore keeps .env, secrets, backups, .git, vendor and node_modules out of this layer.
COPY . .

RUN composer install --no-dev --optimize-autoloader

RUN docker-php-ext-install opcache

RUN chown -R www-data:www-data storage bootstrap/cache
