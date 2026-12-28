FROM php:8.2-apache

# Install library PostgreSQL & ekstensi PHP yang dibutuhkan
RUN apt-get update && apt-get install -y --no-install-recommends \
        libpq-dev \
        libzip-dev \
        unzip \
    && docker-php-ext-install pdo pdo_pgsql pdo_mysql zip \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*

# Izinkan .htaccess di /var/www/html
RUN sed -i '/<Directory \/var\/www\/>/,/<\/Directory>/ s/AllowOverride None/AllowOverride All/' /etc/apache2/apache2.conf

# Salin seluruh kode aplikasi ke document root Apache
COPY . /var/www/html/

# Pastikan folder data tersedia & izin akses sesuai untuk www-data
RUN mkdir -p /var/www/html/data \
    && chown -R www-data:www-data /var/www/html

EXPOSE 80
