#!/bin/bash
# Copia de seguridad de MANTIA en producción: base de datos + fotos/firmas.
# Uso (desde MANTIA_BACKEND):  ./docker/backup.sh
# Guarda en backups/ y borra las copias de más de 14 días.
set -e
cd "$(dirname "$0")/.."
mkdir -p backups
FECHA=$(date +%F_%H%M)
DC="docker compose -f docker-compose.prod.yml --env-file .env.production"

$DC exec -T db sh -c 'pg_dump -U "$POSTGRES_USER" -d "$POSTGRES_DB" -Fc' > "backups/mantia_$FECHA.dump"
docker run --rm -v mantia_prod_storage:/datos:ro -v "$PWD/backups":/copia alpine \
    tar czf "/copia/storage_$FECHA.tar.gz" -C /datos .

find backups -name "mantia_*.dump" -mtime +14 -delete
find backups -name "storage_*.tar.gz" -mtime +14 -delete

echo "Copia lista: backups/mantia_$FECHA.dump y backups/storage_$FECHA.tar.gz"
