#!/usr/bin/env bash
set -euo pipefail

APP_DIR="${APP_DIR:-/var/www/bigbridz-edu-api/laravel-demo-app-sc}"
CONTAINER="${CONTAINER:-bigbridz-edu-api}"
APP_USER="${APP_USER:-ubuntu}"
APP_GROUP="${APP_GROUP:-www-data}"

# SSM RunShellScript runs as root with HOME unset; Composer requires HOME.
export HOME="${HOME:-/root}"
export COMPOSER_HOME="${COMPOSER_HOME:-${HOME}/.composer}"
export COMPOSER_ALLOW_SUPERUSER=1

cd "${APP_DIR}"

if [ ! -f .env ]; then
  echo "Missing production .env in ${APP_DIR}"
  exit 1
fi

if ! grep -q '^CORS_ALLOWED_ORIGINS=' .env; then
  echo 'CORS_ALLOWED_ORIGINS=https://edu.bigbridz.com' >> .env
fi

if [ "$(id -u)" -eq 0 ]; then
  chown -R "${APP_USER}:${APP_GROUP}" "${APP_DIR}"
  chown "${APP_USER}:${APP_GROUP}" "${APP_DIR}/.env"
  chmod 640 "${APP_DIR}/.env"
fi

# PHP-FPM runs as www-data and must be able to write uploaded photos.
chown -R "${APP_USER}:${APP_GROUP}" "${APP_DIR}/storage" "${APP_DIR}/bootstrap/cache"
find "${APP_DIR}/storage" "${APP_DIR}/bootstrap/cache" -type d -exec chmod ug+rwx,g+s {} \;
find "${APP_DIR}/storage" "${APP_DIR}/bootstrap/cache" -type f -exec chmod ug+rw {} \;

composer install --no-dev --optimize-autoloader --no-interaction --ignore-platform-req=php

sudo docker exec "${CONTAINER}" php artisan migrate --force
# Host nginx serves APP_DIR/public. A relative link works on the host and
# inside the PHP container; artisan storage:link writes /var/www/html/...
ln -sfn ../storage/app/public "${APP_DIR}/public/storage"
sudo docker exec "${CONTAINER}" php artisan config:clear
sudo docker exec "${CONTAINER}" php artisan config:cache
sudo docker exec "${CONTAINER}" php artisan route:cache
sudo docker exec "${CONTAINER}" php artisan view:cache
sudo docker restart "${CONTAINER}"

echo "Production backend deploy completed"
