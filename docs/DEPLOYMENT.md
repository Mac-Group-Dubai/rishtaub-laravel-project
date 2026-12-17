# Deployment

The hosting provider is not decided yet, so this guide works on any server that can run PHP 8.3 and MySQL 8.
Pick the section that matches the hosting, the checklist at the end is the same for all.

| Hosting type | Good for | Needs |
|---|---|---|
| **VPS** (Ubuntu 22.04 or 24.04; DigitalOcean, Hetzner, Contabo, AWS Lightsail ...) | Recommended. Full control, cheap | Basic Linux knowledge |
| **Shared hosting with SSH** (cPanel ...) | Small budget | PHP 8.3, MySQL 8.0.16+, SSH, ability to point the domain at the `public/` folder, cron |
| **PaaS** (Railway, Render, Forge + any VPS) | Less server work | Use the same `.env`, run `deploy.sh` steps as the build and release commands |

Shared hosting without SSH and without PHP 8.3 can not run this project.

## 1. VPS (Ubuntu) one time setup

```bash
# system
sudo apt update && sudo apt -y upgrade
sudo apt -y install nginx mysql-server git unzip curl ufw fail2ban
sudo apt -y install php8.3-fpm php8.3-cli php8.3-mysql php8.3-mbstring php8.3-xml php8.3-curl php8.3-zip php8.3-bcmath
curl -sS https://getcomposer.org/installer | php && sudo mv composer.phar /usr/local/bin/composer

# firewall: only SSH, HTTP, HTTPS (MySQL stays closed to the internet)
sudo ufw allow OpenSSH && sudo ufw allow 'Nginx Full' && sudo ufw enable
```

Database with its own user (never use `root` in the app):

```sql
CREATE DATABASE rishtahub CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'rishtahub_app'@'localhost' IDENTIFIED BY 'a-long-random-password';
GRANT ALL PRIVILEGES ON rishtahub.* TO 'rishtahub_app'@'localhost';
FLUSH PRIVILEGES;
```

Code and first start:

```bash
cd /var/www
sudo git clone <repository-url> rishtahub-api
sudo chown -R $USER:www-data rishtahub-api && cd rishtahub-api
cp .env.production.example .env && nano .env      # fill in the values
composer install --no-dev --prefer-dist --optimize-autoloader
php artisan key:generate --force
php artisan migrate --force
php artisan optimize
chmod -R ug+rwX storage bootstrap/cache
```

Web server: copy `deploy/nginx.conf.example` to `/etc/nginx/sites-available/rishtahub-api`, change the domain,
enable it (`ln -s` into `sites-enabled`), then `sudo nginx -t && sudo systemctl reload nginx`.
HTTPS: `sudo certbot --nginx -d api.example.com`.

Scheduler and backups: `crontab -e` and add the lines of `deploy/crontab.example`.
For the backup put the database password in `~/.my.cnf` (`[client]` `user=...` `password=...`, `chmod 600`).

## 2. Shared hosting (cPanel)

1. Make a database and a database user in cPanel, note the host name (often `localhost`).
2. Upload the code by Git (Git Version Control) or zip, to a folder **above** the public web folder, for example `~/rishtahub-api`.
3. Point the (sub)domain `api.example.com` to `~/rishtahub-api/public` (cPanel: Domains, Document Root). The `.env` and the rest of the code must not be inside a public folder.
4. In SSH: `composer install --no-dev -o`, create `.env` from `.env.production.example`, `php artisan key:generate --force`, `php artisan migrate --force`, `php artisan optimize`.
5. Cron job (cPanel, every minute): `cd ~/rishtahub-api && /usr/local/bin/php artisan schedule:run`.
6. Make sure the PHP version of the domain is 8.3 (cPanel: Select PHP Version).

## 3. Every later deploy

```bash
cd /var/www/rishtahub-api
./deploy/deploy.sh
APP_URL=https://api.example.com ./deploy/post-deploy-check.sh
```

`deploy.sh` does: maintenance mode on, `git pull`, `composer install --no-dev --optimize-autoloader`, `php artisan migrate --force`,
`php artisan optimize:clear` then `php artisan optimize` (this builds the **config, route, event and view caches**), folder
permissions, maintenance mode off. If a step fails the site stays in maintenance mode on purpose.

Cache commands one by one, if you need them: `php artisan config:cache`, `route:cache`, `event:cache`, `view:cache`, and
`php artisan optimize:clear` to remove them all. Important: after editing `.env` on a server run `php artisan config:cache` again
(a cached config does not read `.env`). The code only calls `env()` inside `config/`, so caching is safe.

## 4. Rollback

```bash
php artisan down
git log --oneline -5                       # find the last good commit or tag
git checkout <good-commit-or-tag>
composer install --no-dev --prefer-dist --optimize-autoloader
php artisan migrate:rollback --step=1      # ONLY if the bad deploy added a migration, and only after taking a backup
php artisan optimize
php artisan up
```

Tag every release (`git tag v1.0.0 && git push --tags`) so there is always a clear point to go back to.
If data was damaged, restore the latest `/var/backups/rishtahub-<date>.sql.gz` (`gunzip -c file | mysql rishtahub`).

## 5. Go-live plan (moving from Supabase to this API)

1. Deploy to a **staging** address first (for example `api-staging.example.com`) with its own empty database. Run the Postman collection there
   (needs `AUTH_RATE_LIMIT=1000` on staging only; never on production).
2. Pick a quiet time. Put the website in a short "maintenance" state so nobody writes data during the move.
3. Export from Supabase: child tables first, `profiles` last (see README), and `auth_users_rows.csv` (see `docs/IMPORT_USERS.md`).
4. On the production server copy the CSV files to `storage/app/import/` and run:
   ```bash
   php artisan migrate --force
   php artisan rishtahub:import --all --no-fk-checks
   php artisan rishtahub:import-users
   php artisan db:seed --class=LiveContentSeeder
   php artisan rishtahub:make-admin <admin-email>
   ```
5. **Delete the CSV files** (`rm storage/app/import/*.csv`). They contain personal data and password hashes.
6. Check by hand: log in as an old member, search, send an interest, chat, open the admin screens.
7. Switch the website to the new API (`VITE_API_BASE_URL`), redeploy the website.
8. Keep the Supabase project untouched for 1 to 2 weeks as the way back. Switch back by changing `VITE_API_BASE_URL` again.

Still open and needed for "exactly like before": profile photo upload and realtime chat (see `docs/FRONTEND_MIGRATION.md`).

## 6. Deployment checklist

### Before the first deploy

- [ ] Code is in the Git repository, `main` is green (`php artisan test` passes)
- [ ] Domain for the API and for the website, DNS pointing to the server
- [ ] HTTPS certificate (certbot) works
- [ ] Database created, app user created (not root), port 3306 closed to the internet
- [ ] `.env` made from `.env.production.example` and **not** in Git
- [ ] `APP_ENV=production` and `APP_DEBUG=false`
- [ ] `APP_KEY` generated once and saved in a password manager (changing it later logs everyone out)
- [ ] `APP_URL` is the real https address, `FRONTEND_URL` and `CORS_ALLOWED_ORIGINS` are the website address
- [ ] Mail settings are real (`MAIL_MAILER=smtp`), and a test registration really receives the verification email
- [ ] `REQUIRE_EMAIL_VERIFICATION=true`, `AUTH_RATE_LIMIT=5`, `API_TOKEN_MINUTES=43200`
- [ ] `LOG_STACK=daily`, `LOG_LEVEL=warning`
- [ ] Web server serves **only** `public/`, hidden files and `storage`, `vendor`, `database` are blocked
- [ ] Firewall allows only SSH, HTTP, HTTPS; SSH by key; fail2ban on

### Every deploy

- [ ] Tests pass on the commit that is deployed
- [ ] Database backup taken (the nightly one is enough for small changes; take a fresh one before a migration)
- [ ] `./deploy/deploy.sh` finished without errors
- [ ] `./deploy/post-deploy-check.sh` says "All checks passed"
- [ ] A real login and one write (for example a contact message) work from the website
- [ ] Release tagged in Git

### After go-live and ongoing

- [ ] Scheduler cron runs (`php artisan schedule:list` shows the token cleanup)
- [ ] Nightly backup file appears, and a restore was tried once on another machine
- [ ] `storage/logs/laravel-<date>.log` checked after the first day; look for `request_id` of any 500
- [ ] Import CSV files and the old Supabase exports are deleted from the server
- [ ] Admin password is long and unique, a second admin exists, and the old `admin123` account does not
- [ ] OS and PHP security updates (`unattended-upgrades`), `composer audit` once a month
- [ ] Disk space and database size watched
