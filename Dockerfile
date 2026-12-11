# =========================
# Frontend build
# =========================
FROM node:22-alpine AS frontend

WORKDIR /app

COPY package*.json ./
RUN npm ci

COPY vite.config.js postcss.config.js tailwind.config.js ./
COPY resources/ resources/
COPY app/ app/
RUN npm run build


# =========================
# Laravel / Apache
# =========================
FROM php:8.2-apache

# Install system dependencies and PHP extensions
RUN apt-get update && apt-get install -y --no-install-recommends \
    git \
    unzip \
    libzip-dev \
    libpng-dev \
    libjpeg-dev \
    libfreetype6-dev \
    libonig-dev \
    libxml2-dev \
    libicu-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install \
        pdo_mysql \
        mbstring \
        exif \
        pcntl \
        bcmath \
        gd \
        intl \
        zip \
    && rm -rf /var/lib/apt/lists/*

# Install Composer
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

# Copy Laravel application
COPY . .

# Install PHP dependencies
RUN mkdir -p bootstrap/cache storage/app/private storage/app/public storage/framework/cache/data \
    storage/framework/sessions storage/framework/views storage/logs \
    && composer install \
    --no-dev \
    --optimize-autoloader \
    --no-interaction

# Copy Vite production build
COPY --from=frontend /app/public/build ./public/build

# Laravel writable directories
RUN chown -R www-data:www-data \
    storage \
    bootstrap/cache

# Configure Apache to serve Laravel's public directory
ENV APACHE_DOCUMENT_ROOT=/var/www/html/public
ENV PORT=8080

RUN sed -ri \
    -e 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' \
    /etc/apache2/sites-available/000-default.conf \
    /etc/apache2/apache2.conf \
    && sed -ri 's/^Listen 80$/Listen ${PORT}/' /etc/apache2/ports.conf \
    && sed -ri 's/<VirtualHost \*:80>/<VirtualHost *:${PORT}>/' /etc/apache2/sites-available/000-default.conf \
    && a2dismod mpm_event mpm_worker \
    && a2enmod mpm_prefork rewrite

# Use the build-time module selection even if the runtime has extra enabled modules.
RUN for module in /etc/apache2/mods-enabled/*.load /etc/apache2/mods-enabled/*.conf; do \
        if [ -f "$module" ]; then printf 'Include /etc/apache2/mods-available/%s\n' "${module##*/}"; fi; \
    done > /etc/apache2/sorsupport-modules.conf \
    && sed -i \
        -e 's@^IncludeOptional mods-enabled/\*\.load$@Include /etc/apache2/sorsupport-modules.conf@' \
        -e '/^IncludeOptional mods-enabled\/\*\.conf$/d' \
        /etc/apache2/apache2.conf \
    && grep -Fxq 'Include /etc/apache2/sorsupport-modules.conf' /etc/apache2/apache2.conf

# Use inherited stdout for logs, including when the volume bootstrap starts as root.
RUN sed -ri \
    -e 's@^([[:space:]]*(ErrorLog|CustomLog) )\$\{APACHE_LOG_DIR\}/[^ ]+@\1"|/bin/cat"@' \
    /etc/apache2/apache2.conf /etc/apache2/sites-available/000-default.conf \
    /etc/apache2/conf-available/other-vhosts-access-log.conf

# Never serve private ticket attachments directly
COPY docker/private-storage.conf /etc/apache2/conf-available/private-storage.conf
RUN a2enconf private-storage

RUN printf '%s\n' 'ServerTokens Prod' 'ServerSignature Off' > /etc/apache2/conf-available/zz-server-identity.conf \
    && a2enconf zz-server-identity \
    && printf '%s\n' 'expose_php = Off' > "$PHP_INI_DIR/conf.d/zz-server-identity.ini" \
    && apache2ctl configtest

EXPOSE 8080

# The Apache base image assigns www-data UID and GID 33.
USER 33:33
CMD ["bash", "docker/start.sh"]
