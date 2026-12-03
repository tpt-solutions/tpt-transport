# Single-container image for Render: nginx and php-fpm in one container, because a Render web
# service exposes one port and private services cannot share a localhost socket with nginx.
# Built from the repository root (dockerContext: .). Compose uses the root Dockerfile instead.
FROM php:8.6-fpm-alpine

RUN apk add --no-cache \
    nginx \
    postgresql-dev \
    libpng-dev \
    libjpeg-turbo-dev \
    freetype-dev \
    libxml2-dev \
    oniguruma-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install pdo pdo_pgsql pgsql mbstring exif pcntl bcmath gd

# Same OPcache settings as the root Dockerfile
RUN echo 'opcache.enable=1' >> /usr/local/etc/php/conf.d/opcache.ini \
    && echo 'opcache.memory_consumption=256' >> /usr/local/etc/php/conf.d/opcache.ini \
    && echo 'opcache.max_accelerated_files=10000' >> /usr/local/etc/php/conf.d/opcache.ini \
    && echo 'opcache.validate_timestamps=0' >> /usr/local/etc/php/conf.d/opcache.ini

# php-fpm clears the environment by default; the app reads DB_* and secrets with getenv()
RUN printf '[www]\nclear_env = no\n' > /usr/local/etc/php-fpm.d/zz-env.conf

COPY --from=composer:latest /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

# Dependencies first, so code changes do not reinstall them
COPY backend/composer.json backend/composer.lock ./
RUN composer install --no-dev --optimize-autoloader --no-interaction

COPY backend/ .

# Migrations live beside backend/ in the repo. migrate.php and Core\Migration resolve them as
# ../../../database/migrations from src/Core, which is /var/www/database in this image.
COPY database/ /var/www/database/

# Passenger PWA source (the page does not load the webpack bundles, so dist/ and node_modules/ are left out)
COPY frontend/passenger/index.html frontend/passenger/manifest.json frontend/passenger/sw.js /var/www/passenger/
COPY frontend/passenger/css /var/www/passenger/css
COPY frontend/passenger/js /var/www/passenger/js
COPY frontend/passenger/locales /var/www/passenger/locales

COPY deploy/render/default.conf /etc/nginx/http.d/default.conf
COPY deploy/render/start.sh /usr/local/bin/start

RUN chown -R www-data:www-data /var/www/html \
    && chmod +x /usr/local/bin/start

# Render routes traffic to this port (see default.conf)
EXPOSE 10000

CMD ["/usr/local/bin/start"]
