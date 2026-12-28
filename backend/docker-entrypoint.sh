#!/bin/bash
set -e

# Pasos que no impiden arrancar: si fallan, se ve por qué.
aviso() { echo "[entrypoint] AVISO: $*" >&2; }

# Clear stale bootstrap cache (prevents "Class not found" from old package discovery)
echo "[entrypoint] Clearing bootstrap cache..."
rm -f /var/www/html/bootstrap/cache/packages.php
rm -f /var/www/html/bootstrap/cache/services.php
# config.php cacheado congela env() — eliminarlo permite que tests/bootstrap.php
# imponga sqlite ANTES de Laravel cargar config. Sin esto, pest --coverage ejecuta
# contra la BD pgsql cacheada.
rm -f /var/www/html/bootstrap/cache/config.php

# Install dependencies if vendor is missing OR if path packages are not linked
# (handles fresh anonymous volumes AND the case where autoload.php exists but
# path packages like ceedcv-maya/shared-auth-laravel were dropped from the volume)
if [ ! -f /var/www/html/vendor/autoload.php ] || [ ! -d /var/www/html/vendor/ceedcv-maya/shared-auth-laravel ]; then
    # Sync only ceedcv-maya/* path packages in lock (handles stale lock when a new shared package is added)
    composer update "ceedcv-maya/*" --no-install --no-interaction --ignore-platform-reqs --no-scripts \
        || aviso "composer update de ceedcv-maya/* ha fallado; se instala con el composer.lock que hay"
    echo "[entrypoint] vendor incomplete. Running composer install..."
    composer install --optimize-autoloader --no-interaction --ignore-platform-reqs --no-scripts
fi

# Ensure storage directories exist (may be missing on fresh clone)
mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs
chmod -R 775 storage
chown -R www-data:www-data storage 2>/dev/null || true

# Regenerate package discovery cache matching installed packages
echo "[entrypoint] Running package:discover..."

php artisan package:discover --ansi \
    || aviso "package:discover ha fallado; pueden faltar proveedores de servicios"

# Ensure public storage symlink exists for media file serving
php artisan storage:link --force || aviso "storage:link ha fallado"

# Devolver al UID/GID del host los archivos generados por composer (que corre
# como root en este entrypoint). Detectamos el UID del host mirando el owner
# del composer.json bind-mounted (siempre presente, conserva UID original).
# Sin esto, `composer update` desde el host falla con "Permission denied"
# porque vendor/ y composer.lock quedan root:root tras este script.
HOST_UID="$(stat -c %u /var/www/html/composer.json 2>/dev/null || echo 0)"
HOST_GID="$(stat -c %g /var/www/html/composer.json 2>/dev/null || echo 0)"
if [ "$HOST_UID" != "0" ]; then
    chown -R "${HOST_UID}:${HOST_GID}" \
        /var/www/html/vendor \
        /var/www/html/composer.lock \
        /var/www/html/bootstrap/cache \
        2>/dev/null || true
fi

exec "$@"
