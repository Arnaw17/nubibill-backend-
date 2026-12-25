FROM php:8.4-apache

# Install system dependencies & libraries required by Laravel and extensions
RUN apt-get update && apt-get install -y \
    ca-certificates \
    git \
    curl \
    libpng-dev \
    libonig-dev \
    libxml2-dev \
    libzip-dev \
    libicu-dev \
    zip \
    unzip \
    && update-ca-certificates \
    && apt-get clean && rm -rf /var/lib/apt/lists/*

# Install required PHP extensions
RUN docker-php-ext-configure intl \
    && docker-php-ext-install pdo_mysql mbstring exif pcntl bcmath gd zip intl opcache

# Enable Apache rewrite, headers, and request-timeout (Slowloris) modules
RUN a2enmod rewrite headers reqtimeout

# Configure Apache DocumentRoot to point to Laravel's /public directory
ENV APACHE_DOCUMENT_ROOT=/var/www/html/public
RUN sed -ri -e 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf
RUN sed -ri -e 's!/var/www/!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf

# Configure Apache to listen on $PORT dynamically (required by Render)
RUN sed -ri -e 's!Listen 80!Listen ${PORT}!g' /etc/apache2/ports.conf
RUN sed -ri -e 's!<VirtualHost \*:80>!<VirtualHost \*:${PORT}>!g' /etc/apache2/sites-available/*.conf

# Configure Apache & PHP settings: keep tight defaults globally and allow 512MB only on OTA/data-transfer routes
RUN { \
    echo 'upload_max_filesize = 512M'; \
    echo 'post_max_size = 512M'; \
    echo 'memory_limit = 512M'; \
    echo 'max_execution_time = 600'; \
    echo 'max_input_time = 600'; \
    echo 'expose_php = Off'; \
} > /usr/local/etc/php/conf.d/uploads.ini \
    && { \
    echo 'ServerTokens Prod'; \
    echo 'ServerSignature Off'; \
    echo 'TraceEnable Off'; \
    echo 'LimitRequestBody 26214400'; \
    echo 'LimitRequestFields 50'; \
    echo 'LimitRequestFieldSize 8190'; \
    echo 'LimitRequestLine 8190'; \
    echo 'Timeout 60'; \
    echo '<IfModule mod_reqtimeout.c>'; \
    echo '    RequestReadTimeout header=10-20,MinRate=500 body=20,MinRate=500'; \
    echo '</IfModule>'; \
    echo '<LocationMatch "^/api/v1/(superuser/(releases|data-transfer)|telemetry/local-sql-chunk)">'; \
    echo '    LimitRequestBody 536870912'; \
    echo '</LocationMatch>'; \
} > /etc/apache2/conf-available/limits.conf \
    && a2enconf limits

# Set default environment variables (supply APP_KEY and DB_PASSWORD at runtime)
ENV PORT=10000 \
    APP_NAME="NubiBill" \
    APP_ENV="production" \
    APP_DEBUG="false" \
    DB_CONNECTION="mysql" \
    DB_HOST="mysql-25266586-arnaw2017-455d.d.aivencloud.com" \
    DB_PORT="10591" \
    DB_DATABASE="defaultdb" \
    DB_USERNAME="avnadmin" \
    DB_SSL_VERIFY="false" \
    MYSQL_ATTR_SSL_CA="/etc/ssl/certs/ca-certificates.crt"

# Install Composer
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Set working directory
WORKDIR /var/www/html

# Copy project files
COPY . /var/www/html

# Install Composer dependencies (optimised for production)
RUN composer install --no-interaction --prefer-dist --optimize-autoloader --no-dev

# Set permissions for Laravel storage and cache directories
RUN mkdir -p /var/www/html/storage/app/private/releases /var/www/html/storage/app/public \
    && chown -R www-data:www-data /var/www/html/storage /var/www/html/bootstrap/cache \
    && chmod -R 775 /var/www/html/storage /var/www/html/bootstrap/cache

# Copy entrypoint script and set permissions
COPY docker-entrypoint.sh /usr/local/bin/docker-entrypoint.sh
RUN chmod +x /usr/local/bin/docker-entrypoint.sh

EXPOSE 10000

ENTRYPOINT ["/usr/local/bin/docker-entrypoint.sh"]
CMD ["apache2-foreground"]
