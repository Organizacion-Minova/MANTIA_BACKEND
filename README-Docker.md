# MANTIA con Docker: LOCAL y PRODUCCIÓN

Hay **dos entornos separados**. Pueden estar encendidos a la vez en el mismo PC: no comparten
contenedores, base de datos ni puertos.

| | LOCAL (desarrollo) | PRODUCCIÓN |
|---|---|---|
| Archivo | `docker-compose.yml` | `docker-compose.prod.yml` |
| Variables | `.env.docker` | `.env.production` |
| Imágenes | `Dockerfile` (backend y frontend) | `Dockerfile.prod` (backend y frontend) |
| Código | Montado: lo que guardas se ve al instante | Copiado y compilado dentro de la imagen |
| Backend | `php artisan serve` | PHP-FPM + OPcache, sin paquetes de desarrollo |
| Frontend | Vite con recarga automática | `npm run build` servido por Nginx |
| Página | http://localhost:5173 | http://localhost:8080 (o tu dominio) |
| API | http://localhost:8000 | Mismo dominio que la página (`/api`) |
| Correos (Mailpit) | http://localhost:8025 | http://127.0.0.1:8026 |
| PostgreSQL | `localhost:5433` (para DBeaver/pgAdmin) | Sin puerto público |
| Base de datos (volumen) | `mantia_dev_postgres` | `mantia_prod_postgres` |
| IA | Ollama de tu PC (o `--profile ia`) | Ollama del servidor (o `--profile ia`) |

`MANTIA_BACKEND` y `MANTIA_FRONTEND` deben estar una al lado de la otra (por ejemplo en `~/Proyectos`).

---

## LOCAL (desarrollo)

Primera vez (el instalador ya crea `.env.docker` con claves nuevas):

```bash
cd ~/Proyectos/MANTIA_BACKEND
docker compose up -d --build        # la primera vez tarda: instala composer y npm
docker compose ps                   # todos "Up" / "healthy"
docker compose exec backend php artisan db:seed --force
# Regístrate en http://localhost:5173 y luego:
docker compose exec backend php artisan mantia:superadmin
```

Uso diario:

| Quiero… | Comando |
|---|---|
| Encender | `docker compose up -d` |
| Apagar | `docker compose stop` |
| Ver errores | `docker compose logs -f backend` |
| Correr migraciones nuevas | `docker compose exec backend php artisan migrate` |
| Instalar un paquete de PHP | `docker compose exec backend composer require paquete` |
| Instalar un paquete de npm | `docker compose exec frontend npm install paquete` |
| Entrar a la base de datos | `docker compose exec db psql -U postgres -d Mantia_db` |
| Borrar TODO y empezar de cero | `docker compose down -v` (borra la base de datos local) |

Después de `git pull` normalmente no hay que reconstruir; solo si cambió el `Dockerfile`:
`docker compose up -d --build`.

## PRODUCCIÓN

```bash
cd ~/Proyectos/MANTIA_BACKEND
alias mprod='docker compose -f docker-compose.prod.yml --env-file .env.production'
mprod up -d --build
mprod ps
mprod exec backend php artisan db:seed --force
# Regístrate en http://localhost:8080 y luego:
mprod exec backend php artisan mantia:superadmin
```

Para dejar el atajo `mprod` guardado: `echo "alias mprod='docker compose -f docker-compose.prod.yml --env-file .env.production'" >> ~/.bashrc`

Paso a paso completo (red local por IP, CloudPanel, HTTPS, copias, rollback y pruebas):
[`docs/despliegue/README.md`](docs/despliegue/README.md).

## IA local (Ollama)

**Opción A – Ollama instalado en el PC/servidor (recomendada, usa la tarjeta de video):**

```bash
curl -fsSL https://ollama.com/install.sh | sh
ollama pull qwen2.5:3b
sudo systemctl edit ollama        # agrega estas dos líneas y guarda:
# [Service]
# Environment="OLLAMA_HOST=0.0.0.0"
sudo systemctl restart ollama
```

En `.env.docker` / `.env.production`: `OLLAMA_URL=http://host.docker.internal:11434`.

**Opción B – Ollama dentro de Docker (sin instalar nada):**

```bash
docker compose --profile ia up -d
docker compose exec ollama ollama pull qwen2.5:3b
```

y `OLLAMA_URL=http://ollama:11434`. Funciona con CPU (más lento).

## Problemas comunes

| Síntoma | Solución |
|---|---|
| `port is already allocated` | Otro contenedor usa ese puerto: `docker ps` y `docker rm -f <nombre>` |
| `password authentication failed` | La base se creó con otra clave. Local: `docker compose down -v` y `up -d` |
| La IA no responde | `curl http://localhost:11434` en el PC; revisa `OLLAMA_HOST=0.0.0.0` |
| No llegan correos | Abre Mailpit y revisa `docker compose logs worker` |
| `Permission denied` en `storage` | `sudo chown -R $USER:$USER ~/Proyectos/MANTIA_BACKEND` |
