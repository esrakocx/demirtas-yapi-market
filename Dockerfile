FROM php:8.3-apache

RUN apt-get update && apt-get install -y --no-install-recommends \
    libzip-dev unzip libxml2-dev libsqlite3-dev \
    && docker-php-ext-install pdo_mysql pdo_sqlite zip xml \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*

ENV APACHE_DOCUMENT_ROOT=/var/www/html/public
RUN sed -ri -e 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf \
    && sed -ri -e 's!/var/www/!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf

WORKDIR /var/www/html
COPY . /var/www/html
RUN mkdir -p storage/uploads storage/exports && chown -R www-data:www-data storage

EXPOSE 80

# Fly.io mounts the persistent volume at runtime as root. Ensure Apache's
# www-data user can create and update the SQLite database on every startup.
CMD ["sh", "-c", "mkdir -p /var/www/html/storage/uploads /var/www/html/storage/exports && chown -R www-data:www-data /var/www/html/storage && exec apache2-foreground"]
