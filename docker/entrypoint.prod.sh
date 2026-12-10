#!/bin/sh
# Arranque de producción (backend, worker y scheduler).
set -e

if [ -z "$APP_KEY" ]; then
    echo "ERROR: falta APP_KEY en .env.production"
    exit 1
fi

# El volumen de storage/app puede venir vacío la primera vez
mkdir -p storage/app/public storage/app/private storage/framework/cache \
    storage/framework/sessions storage/framework/views storage/logs bootstrap/cache

if [ "$RUN_MIGRATIONS" = "true" ]; then
    echo "Aplicando migraciones..."
    php artisan migrate --force
fi

# Caché de configuración, rutas y vistas (se genera con las variables del servidor)
php artisan config:cache
php artisan route:cache
php artisan view:cache >/dev/null 2>&1 || true

exec "$@"
