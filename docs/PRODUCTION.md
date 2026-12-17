# Production go-live

Run `php artisan rishtahub:preflight` on the server. Every [FAIL] must be fixed, every [WARN] looked at.

## Needs a server with
PHP 8.3 (extensions: gd, mbstring, pdo_mysql, fileinfo), MySQL 8, nginx, Supervisor, HTTPS (Let's Encrypt).
Reverb needs a long running process, so a VPS or cloud server. Shared hosting cannot run realtime.

## Before the first deploy
1. Rotate every key that was ever pasted into a chat or committed: the Supabase secret key, DB passwords.
2. Copy `.env.production.example` to `.env` on the server and fill it. Never commit `.env`.
3. `php artisan key:generate` (once only, a new key logs everyone out).
4. Create a real admin: `php artisan rishtahub:make-admin you@yourdomain.com`, then remove `admin@rishtahub.local`.
5. `composer audit`, then `composer update` and `php artisan test` locally. (28 advisories were reported on 2026-12-16.)
6. Check git has no secrets or CSV exports: `git ls-files storage/app/import .env`. Both must print nothing.

## Deploy
    bash deploy/deploy.sh

## First time data (on the server)
    php artisan rishtahub:import --all --no-fk-checks     (profiles and other tables, CSVs in storage/app/import)
    php artisan rishtahub:import-users                    (auth_users_rows.csv, keeps logins)
    php artisan rishtahub:import-photos --url=... --key=... --base-url=https://api.yourdomain.com
Then delete the CSV files from `storage/app/import` and rotate the Supabase key.

## Web server and realtime
- `deploy/nginx-rishtahub.conf`: HTTPS, 60M upload, websocket proxy on /app.
- `deploy/supervisor-reverb.conf`: keeps Reverb (and the queue) running.
- Set `allowed_origins` in `config/reverb.php` and `allowed_origins` in `config/cors.php` to the website address only.
- Website `.env`: `VITE_API_URL`, `VITE_REVERB_APP_KEY`, `VITE_REVERB_HOST=api.yourdomain.com`, `VITE_REVERB_PORT=443`, `VITE_REVERB_SCHEME=https`.

## Cron and backups
    * * * * * cd /var/www/rishtahub-api && php artisan schedule:run >> /dev/null 2>&1
    15 3 * * * cd /var/www/rishtahub-api && php artisan sanctum:prune-expired --hours=24
    30 3 * * * mysqldump --single-transaction rishtahub | gzip > /backups/rishtahub-$(date +\%F).sql.gz
    45 3 * * * tar czf /backups/photos-$(date +\%F).tgz -C /var/www/rishtahub-api/storage/app/public profile-photos
Keep backups on another machine or bucket, and test one restore.

## After go-live
- Register, verify email, login, upload a photo, send a chat message on two browsers (realtime).
- Watch `storage/logs/laravel.log` and `storage/logs/reverb.log` for the first day.
- Roll back: `git checkout <last good commit>` then `bash deploy/deploy.sh`. Take a DB backup before every deploy that migrates.
