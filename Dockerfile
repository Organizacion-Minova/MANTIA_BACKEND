# MANTIA API - imagen de DESARROLLO (LOCAL)
# El código NO se copia: docker-compose.yml monta la carpeta del proyecto,
# así cada cambio que guardas se ve al instante sin reconstruir.

FROM php:8.4-cli

RUN apt-get update && apt-get install -y --no-install-recommends \
        git unzip libpq-dev libzip-dev libpng-dev libjpeg62-turbo-dev libfreetype6-dev libxml2-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install pdo_pgsql pgsql bcmath gd zip pcntl \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Composer necesita una carpeta propia cuando el contenedor corre con tu usuario
ENV COMPOSER_HOME=/tmp/composer \
    COMPOSER_CACHE_DIR=/tmp/composer/cache

WORKDIR /var/www/html

COPY docker/entrypoint.sh /usr/local/bin/mantia-entrypoint
RUN sed -i 's/\r$//' /usr/local/bin/mantia-entrypoint && chmod +x /usr/local/bin/mantia-entrypoint

EXPOSE 8000
ENTRYPOINT ["mantia-entrypoint"]
CMD ["php", "artisan", "serve", "--host=0.0.0.0", "--port=8000"]
