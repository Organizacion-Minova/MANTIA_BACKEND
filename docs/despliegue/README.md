# Despliegue de MANTIA en producción — paso a paso

Guía de Implantación API-Front V4 (SENA), Ruta A: **Laravel + React + PostgreSQL + Docker + CloudPanel**.
Resumen de los dos entornos (local y producción): [`README-Docker.md`](../../README-Docker.md).

## Contenido

1. [Matriz técnica](#1-matriz-técnica)
2. [Arquitectura](#2-arquitectura)
3. [Archivos de despliegue](#3-archivos-de-despliegue)
4. [AA2 – Preparar el modo producción](#4-aa2--preparar-el-modo-producción)
5. [AA3 – Runbook: Fase 1 (IP) y Fase 2 (CloudPanel + HTTPS)](#5-aa3--runbook)
6. [Respaldo, restauración y rollback](#6-respaldo-restauración-y-rollback)
7. [Pruebas de humo, logs y SLA](#7-pruebas-de-humo-logs-y-sla)

---

## 1. Matriz técnica

Los cinco ejes de despliegue y cómo se aplican en MANTIA.

![Matriz técnica de despliegue](img/00-matriz-tecnica.png)

## 2. Arquitectura

Solo el contenedor `web` publica un puerto (8080). CloudPanel recibe HTTPS y lo reenvía a ese puerto.
Nginx sirve React y pasa `/api`, `/sanctum` y `/up` a Laravel (PHP-FPM). La base de datos solo es visible en la red `interna`.

![Arquitectura de despliegue](img/01-arquitectura.png)

## 3. Archivos de despliegue

| Archivo | Para qué sirve |
|---|---|
| `MANTIA_BACKEND/Dockerfile.prod` | PHP 8.4-FPM, `composer install --no-dev`, OPcache, usuario sin root |
| `MANTIA_BACKEND/docker-compose.prod.yml` | db, backend, worker, scheduler, web, mailpit y ollama (opcional) |
| `MANTIA_BACKEND/docker-compose.yml` | Entorno LOCAL: código montado, Vite con recarga, Mailpit en :8025 |
| `MANTIA_BACKEND/.env.production.example` | Plantilla de variables (el `.env.production` real nunca va a Git) |
| `MANTIA_BACKEND/docker/entrypoint.prod.sh` | Migraciones + `config:cache`, `route:cache`, `view:cache` al arrancar |
| `MANTIA_BACKEND/docker/php-prod.ini` | PHP de producción: sin errores en pantalla, OPcache, subidas de 20 MB |
| `MANTIA_BACKEND/docker/backup.sh` | Copia de base de datos y fotos; conserva 14 días |
| `MANTIA_FRONTEND/Dockerfile.prod` | `npm run build` + Nginx |
| `MANTIA_FRONTEND/docker/nginx.conf` | Sirve React y reenvía la API a PHP-FPM |
| `config/cors.php` | Orígenes permitidos desde `CORS_ALLOWED_ORIGINS` |
| `bootstrap/app.php` | `trustProxies` para detectar HTTPS detrás de CloudPanel |
| `src/api/axios.js` | `baseURL` desde `VITE_API_URL` (vacío = mismo dominio) |

## 4. AA2 – Preparar el modo producción

### Paso 1. Dockerfile de producción del backend

Dos etapas: la primera instala solo dependencias de producción (`--no-dev`); la segunda es PHP-FPM limpio y corre como `www-data`.

![Dockerfile.prod del backend](img/02-dockerfile-backend.png)

### Paso 2. Variables de entorno de producción

```bash
cd ~/Proyectos/MANTIA_BACKEND
cp .env.production.example .env.production
nano .env.production        # cambia todo lo que dice CAMBIAR
```

![Plantilla .env.production.example](img/06-env-production.png)

### Paso 3. Caché de configuración y rutas, y migraciones

Lo hace el script de arranque del contenedor `backend` cada vez que inicia.

![entrypoint.prod.sh](img/07-entrypoint-prod.png)

### Paso 4. Compilar React y servirlo con Nginx

![Dockerfile.prod del frontend](img/03-dockerfile-frontend.png)

![nginx.conf](img/04-nginx-conf.png)

### Orquestación: docker-compose.prod.yml

Red `interna`, volúmenes `mantia_prod_postgres` y `mantia_prod_storage`, `restart: unless-stopped` y logs con rotación (3 × 10 MB).

![docker-compose.prod.yml](img/05-docker-compose-prod.png)

## 5. AA3 – Runbook

### Fase 1 – red local (IP + puerto)

El instalador crea `.env.production` con la IP del equipo (`hostname -I`) en `APP_URL`, `FRONTEND_URL`, `CORS_ALLOWED_ORIGINS` y `SANCTUM_STATEFUL_DOMAINS`, y con claves nuevas.

![Comandos de la Fase 1](img/08-fase1-comandos.png)

### Fase 2 – CloudPanel, dominio y HTTPS

![Pasos de la Fase 2](img/09-cloudpanel-https.png)

Firewall:

```bash
sudo ufw allow OpenSSH
sudo ufw allow 80,443/tcp
sudo ufw allow from <TU_IP> to any port 8443 proto tcp   # panel de CloudPanel
sudo ufw enable
```

> Docker publica sus puertos por fuera de UFW. Por eso el 8080 se publica solo en
> `127.0.0.1` (`WEB_BIND=127.0.0.1`, el valor por defecto): CloudPanel lo alcanza y desde internet no se ve.
> Para la Fase 1 (entrar por `http://IP:8080`) pon `WEB_BIND=0.0.0.0` y `SESSION_SECURE_COOKIE=false`.

Despliegue en el servidor de CloudPanel (backend y frontend van por separado):

**Backend (API)** – sitio Reverse Proxy `api-mantia.adso-dev-2026.tech` → `http://127.0.0.1:8080`

```bash
cd ~/deployments && git clone -b main git@github.com:Organizacion-Minova/MANTIA_BACKEND.git && cd MANTIA_BACKEND
cp .env.production.example .env.production && nano .env.production   # claves y dominios
docker network create mantia_network                                   # solo la primera vez
alias mprod='docker compose -f docker-compose.prod.yml --env-file .env.production'
mprod run --rm --no-deps --entrypoint "" backend php artisan key:generate --show   # copiar en APP_KEY
mprod up -d --build      # al arrancar ya corre migrate --force y config/route/view:cache
mprod exec backend php artisan db:seed --force                          # solo la primera vez
```

**Frontend** – sitio Reverse Proxy `mantia.adso-dev-2026.tech` → `http://127.0.0.1:5172`

```bash
git clone -b main git@github.com:Organizacion-Minova/MANTIA_FRONTEND.git && cd MANTIA_FRONTEND
docker compose -f docker-compose.prod.yml up -d --build   # compila con VITE_API_URL=https://api-mantia.adso-dev-2026.tech
```

En cada sitio: **SSL/TLS → New Let's Encrypt Certificate**.

## 6. Respaldo, restauración y rollback

![Copias, restauración y rollback](img/10-backup-rollback.png)

Antes de cada actualización: `./docker/backup.sh`. Después de una versión estable: `git tag vX.Y.Z && git push origin vX.Y.Z`.

## 7. Pruebas de humo, logs y SLA

![Pruebas de humo y logs](img/11-pruebas-humo.png)

En el navegador (F12): sin errores CORS, login correcto, crear/editar/eliminar una herramienta y verla después de `mprod restart`.

| Indicador | Meta propuesta | Cómo se mide |
|---|---|---|
| Disponibilidad mensual | 99 % | UptimeRobot sobre `/up` cada 5 min |
| Respuesta de `/api/session` | < 1 s | `curl -w '%{time_total}'` |
| Errores 5xx | 0 en la prueba de humo | Logs de Nginx |
| Restauración (RTO) | < 1 h | Prueba de restauración |
| Pérdida máxima de datos (RPO) | 24 h | Copia diaria 2 a. m. |
