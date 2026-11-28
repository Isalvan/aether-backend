# ==============================================================================
# Etapa 1: Dependencias de producción con Composer
# ==============================================================================
FROM composer:2.8 AS vendor

WORKDIR /app

# Copiar manifiestos de dependencias
COPY composer.json composer.lock ./

# Instalar dependencias sin paquetes de desarrollo ni scripts de ejecución
RUN composer install \
    --no-dev \
    --no-scripts \
    --no-interaction \
    --prefer-dist \
    --optimize-autoloader \
    --ignore-platform-reqs

# ==============================================================================
# Etapa 2: Imagen final de ejecución para producción
# ==============================================================================
FROM php:8.5.12-fpm-alpine

ARG AETHER_VERSION=dev
ENV APP_VERSION=${AETHER_VERSION}

# Instalar bibliotecas de sistema en tiempo de ejecución y herramientas de salud
RUN apk add --no-cache \
    libpng \
    libjpeg-turbo \
    libwebp \
    oniguruma \
    libxml2 \
    libzip \
    libpq \
    fcgi

# Instalar dependencias de compilación temporales, extensiones de PHP y limpiar.
# OPcache no se instala: desde PHP 8.5 forma parte del núcleo.
RUN apk add --no-cache --virtual .build-deps \
    $PHPIZE_DEPS \
    linux-headers \
    libpng-dev \
    libjpeg-turbo-dev \
    libwebp-dev \
    oniguruma-dev \
    libxml2-dev \
    libzip-dev \
    postgresql-dev \
    && docker-php-ext-configure gd --with-jpeg --with-webp \
    && docker-php-ext-install -j$(nproc) \
        pdo_pgsql \
        mbstring \
        exif \
        pcntl \
        bcmath \
        gd \
        zip \
        sockets \
    && pecl install redis \
    && docker-php-ext-enable redis \
    && apk del .build-deps \
    && rm -rf /tmp/pear

# Configurar PHP con valores recomendados y directivas de producción
RUN cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
COPY docker/prod/app/php.ini "$PHP_INI_DIR/conf.d/99-aether.ini"

# Configurar usuario sin privilegios
RUN addgroup -g 1000 appuser && \
    adduser -u 1000 -G appuser -s /bin/sh -D appuser

WORKDIR /var/www/html

# Copiar código fuente y dependencias desde la etapa de construcción
COPY . /var/www/html
COPY --from=vendor /app/vendor /var/www/html/vendor
COPY --from=vendor /usr/bin/composer /usr/bin/composer

# Estructurar directorios, optimizar autoloader, generar OpenAPI y ajustar permisos
RUN mkdir -p \
        storage/framework/cache \
        storage/framework/sessions \
        storage/framework/views \
        storage/logs \
        storage/api-docs \
        bootstrap/cache \
    && composer dump-autoload --optimize --no-dev \
    && rm /usr/bin/composer \
    && APP_ENV=production \
       APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA= \
       DB_CONNECTION=sqlite \
       DB_DATABASE=:memory: \
       CACHE_STORE=array \
       SESSION_DRIVER=array \
       QUEUE_CONNECTION=sync \
       php artisan l5-swagger:generate \
    && chown -R appuser:appuser /var/www/html \
    && chmod -R 775 /var/www/html/storage /var/www/html/bootstrap/cache

# Configurar script de punto de entrada
COPY docker/prod/app/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

USER appuser

EXPOSE 9000

ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
CMD ["php-fpm"]
