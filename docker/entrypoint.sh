#!/bin/sh
# Arranque de DESARROLLO (backend, worker y scheduler).
set -e

# Generar la clave no necesita una clave previa
case "$*" in
    *key:generate*) exec "$@" ;;
esac

if [ -z "$APP_KEY" ]; then
    echo ""
    echo "ERROR: falta APP_KEY en MANTIA_BACKEND/.env.docker"
    echo "Genérala con:  docker compose run --rm --no-deps backend php artisan key:generate --show"
    echo ""
    exit 1
fi

# Solo el contenedor "backend" instala dependencias y migra (los demás esperan)
if [ "$RUN_MIGRATIONS" = "true" ]; then
    if [ ! -f vendor/autoload.php ]; then
        echo "Instalando dependencias de PHP (solo la primera vez)..."
        composer install --no-interaction --prefer-dist
    fi
    mkdir -p storage/app/public storage/framework/cache storage/framework/sessions \
        storage/framework/views storage/logs bootstrap/cache
    php artisan config:clear >/dev/null 2>&1 || true
    php artisan storage:link --force >/dev/null 2>&1 || true
    echo "Aplicando migraciones..."
    php artisan migrate --force
else
    echo "Esperando a que el backend instale dependencias..."
    while [ ! -f vendor/autoload.php ]; do sleep 3; done
fi

exec "$@"
