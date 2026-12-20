FROM php:8.5.12-fpm-alpine

ARG WWWUSER=1000
ARG WWWGROUP=1000

# Instalar dependencias del sistema y extensiones PHP para Alpine
RUN apk add --no-cache \
    bash \
    git \
    curl \
    libpng-dev \
    libjpeg-turbo-dev \
    libwebp-dev \
    oniguruma-dev \
    libxml2-dev \
    libzip-dev \
    postgresql-dev \
    zip \
    unzip \
    linux-headers \
    $PHPIZE_DEPS

# Instalar extensiones PHP (GD con JPEG y WebP: los tickets llegan como foto)
RUN docker-php-ext-configure gd --with-jpeg --with-webp \
    && docker-php-ext-install pdo_pgsql mbstring exif pcntl bcmath gd zip sockets
RUN pecl install redis && docker-php-ext-enable redis

# Límites de subida alineados con producción (imágenes de hasta 3 MB con multipart)
RUN printf "upload_max_filesize = 4M\npost_max_size = 6M\n" > "$PHP_INI_DIR/conf.d/99-aether.ini"

# Obtener Composer desde imagen fija de release
COPY --from=composer:2.8 /usr/bin/composer /usr/bin/composer

# Configurar usuario no root
RUN addgroup -g ${WWWGROUP} appuser && \
    adduser -u ${WWWUSER} -G appuser -s /bin/sh -D appuser

WORKDIR /var/www/html

# El volumen de vendor hereda este propietario la primera vez que se crea
RUN mkdir -p /var/www/html/vendor && chown -R appuser:appuser /var/www/html

USER appuser

EXPOSE 9000
CMD ["php-fpm"]
