#!/bin/sh
set -eu

# Cachear configuración, rutas y eventos en el arranque según variables del entorno
echo "Preparando caché de Laravel para producción..."
php artisan config:cache
php artisan route:cache
php artisan event:cache

exec "$@"
