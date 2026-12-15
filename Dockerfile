FROM php:8.2-fpm

RUN apt-get update && apt-get install -y --no-install-recommends \
        git \
        unzip \
        libicu-dev \
        libpng-dev \
        libjpeg62-turbo-dev \
        libfreetype6-dev \
        libzip-dev \
        libonig-dev \
        default-mysql-client \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" \
        intl \
        gd \
        mysqli \
        pdo \
        pdo_mysql \
        zip \
        exif \
        mbstring \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

COPY . .

RUN composer install --no-interaction --prefer-dist --no-progress --optimize-autoloader \
    && mkdir -p writable/cache writable/logs writable/session writable/debugbar writable/uploads public/uploads/book_cover public/uploads/qr_codes/members public/uploads/qr_codes/loans \
    && mkdir -p /opt/bookhub-defaults \
    && cp -a public/uploads/book_cover/. /opt/bookhub-defaults/book_cover/ \
    && chmod -R a+rX /var/www/html \
    && chown -R www-data:www-data writable public/uploads

COPY docker/php/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

ENTRYPOINT ["entrypoint.sh"]
CMD ["php-fpm"]
