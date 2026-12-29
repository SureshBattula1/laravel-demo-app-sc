#!/usr/bin/env bash
set -euo pipefail

APP_DIR="${APP_DIR:-/var/www/bigbridz-edu-api/laravel-demo-app-sc}"
CONTAINER="${CONTAINER:-bigbridz-edu-api}"

cd "${APP_DIR}"

if [ ! -f .env ]; then
  echo "Missing production .env in ${APP_DIR}"
  exit 1
fi

if ! grep -q '^CORS_ALLOWED_ORIGINS=' .env; then
  echo 'CORS_ALLOWED_ORIGINS=https://edu.bigbridz.com' >> .env
fi

composer install --no-dev --optimize-autoloader --no-interaction --ignore-platform-req=php

sudo docker exec "${CONTAINER}" php artisan migrate --force
sudo docker exec "${CONTAINER}" php artisan storage:link --force || true
sudo docker exec "${CONTAINER}" php artisan config:clear
sudo docker exec "${CONTAINER}" php artisan config:cache
sudo docker exec "${CONTAINER}" php artisan route:cache
sudo docker exec "${CONTAINER}" php artisan view:cache
sudo docker restart "${CONTAINER}"

echo "Production backend deploy completed"
