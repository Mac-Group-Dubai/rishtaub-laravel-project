#!/usr/bin/env bash
# Run on the server from the project folder: bash deploy/deploy.sh
set -euo pipefail

php artisan down --retry=30 || true

git pull --ff-only
composer install --no-dev --optimize-autoloader --no-interaction

php artisan migrate --force
php artisan storage:link || true

php artisan config:cache
php artisan route:cache
php artisan event:cache
php artisan view:cache

php artisan queue:restart || true
php artisan reverb:restart || true

php artisan up
php artisan rishtahub:preflight
