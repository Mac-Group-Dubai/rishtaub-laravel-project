# RishtaHub API

REST API (Laravel 13, PHP 8.3, MySQL 8, Laravel Sanctum) that replaces the Supabase backend of the RishtaHub
matrimonial website. The website keeps its screens; only its data layer talks to this API.

All endpoints live under `/api/v1`. Full list with examples: [docs/API.md](docs/API.md).
Error format: [docs/ERROR_FORMAT.md](docs/ERROR_FORMAT.md).

## What it does

| Area | What is included |
|---|---|
| Auth | Register, login, logout, me, email verification, roles `user` and `admin`, blocked accounts refused |
| Public content | Plans, blogs, success stories, FAQs, contact form |
| Members | Profile search and edit, plan switch, shortlist, ignored list, profile views, quota |
| Interests | Send (profile must be complete), sent and received lists, accept, decline, withdraw |
| Chat | Chatable members, conversations, messages (paging and polling), read marks, unread list, blocks, reports |
| Support | Support tickets, announcements |
| Admin | Full control of everything above, audit log, accounts and roles, dashboard numbers |

## Requirements

- PHP 8.3 or newer with the extensions Laravel needs (mbstring, openssl, pdo_mysql, ctype, json, tokenizer, xml)
- Composer 2
- MySQL 8.0.16 or newer (the schema uses CHECK constraints)
- Git

On Windows the easiest setup is Laragon (Full), which has all of the above.

## Install

```bash
git clone <repository-url> rishtahub-api
cd rishtahub-api
composer install
cp .env.example .env          # on Windows: copy .env.example .env
php artisan key:generate
```

Create two empty databases (one for the app, one for the tests):

```sql
CREATE DATABASE rishtahub      CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE DATABASE rishtahub_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

Fill in the `.env` file (see the table below), then:

```bash
php artisan migrate
```

## Environment variables

Never commit `.env`. Only `.env.example` (without real values) belongs in git.

| Variable | Example | Meaning |
|---|---|---|
| `APP_ENV` | `local` / `production` | Environment |
| `APP_DEBUG` | `true` locally, **`false` on a server** | `true` adds a `debug` block to 500 answers |
| `APP_URL` | `http://127.0.0.1:8000` | Public address of the API (used in the emailed verification link) |
| `FRONTEND_URL` | `http://localhost:8080` | Website address; people land on `/dashboard` there after verifying their email |
| `DB_CONNECTION` | `mysql` | |
| `DB_HOST`, `DB_PORT` | `127.0.0.1`, `3306` | |
| `DB_DATABASE` | `rishtahub` | The tests use `rishtahub_test` (set in `phpunit.xml`) |
| `DB_USERNAME`, `DB_PASSWORD` | | Database login |
| `REQUIRE_EMAIL_VERIFICATION` | `true` | `true` = like the live site (register sends a link, no token until it is clicked). `false` = register verifies the email itself and returns a token (local testing, Postman) |
| `AUTH_RATE_LIMIT` | `5` | Register and login tries per minute per IP. Raise it (for example `1000`) only locally to run the Postman collection without waiting |
| `MAIL_MAILER` | `log` | `log` writes the verification email into `storage/logs`. Use `smtp` and the `MAIL_*` settings on a server |
| `LOG_STACK` | `daily` | Daily log files |
| `LOG_LEVEL` | `debug` locally, `warning` on a server | |

After changing `.env` run `php artisan config:clear`.

## Database

```bash
php artisan migrate                      # creates all tables
php artisan migrate:fresh                # drops everything and creates it again (local only!)
```

### Load the data exported from Supabase (CSV)

1. In Supabase Table Editor export each table as CSV (`<table>_rows.csv`). Export child tables first and `profiles` last.
2. Put the files in `storage/app/import/` (git ignores this folder, the files hold personal data).
3. Run:

```bash
php artisan rishtahub:import --all --no-fk-checks    # every table that has a CSV, parents first
php artisan rishtahub:import profiles --force        # replace one table
```

Tables that already have rows are skipped unless `--force` is given. A failing table is rolled back completely.

### Seeders

```bash
php artisan db:seed --class=LiveContentSeeder
```

Puts the plans, blogs (with authors) and success stories of the live website into MySQL. Safe to run again,
nothing is duplicated.

### First admin

```bash
php artisan rishtahub:make-admin admin@example.com    # asks for a password (8+ characters)
```

More admins can then be created with `POST /api/v1/admin/users`.

## Run

```bash
php artisan serve        # http://127.0.0.1:8000
```

Quick check: open `http://127.0.0.1:8000/api/v1/plans` in a browser.

## Tests

```bash
php artisan test                          # everything
php artisan test --filter=ChatTest        # one file
```

The tests use the separate `rishtahub_test` database and refuse to run on any database whose name does not
contain `test`. Test files in `tests/Feature`: `AuthTest`, `ContentTest`, `ProfilesTest`, `InterestsTest`,
`ChatTest`, `AdminToolsTest`, `ErrorHandlingTest`, `CoverageGapsTest`, `RouteSmokeTest`.
`RouteSmokeTest` calls every route as guest, member and admin and fails on any 5xx answer.

### Postman

Import `RishtaHub_API_Complete.postman_collection.json` and use **Run collection**. Needs the API running, an admin
user (`admin@rishtahub.local` / `admin123` in the collection variables), `REQUIRE_EMAIL_VERIFICATION=false`
and `AUTH_RATE_LIMIT=1000` in the local `.env`. Postman shows every 4xx in red; look at the Passed and Failed numbers.

## Authentication

1. `POST /api/v1/auth/login` returns a `token`.
2. Send it on every private call: `Authorization: Bearer <token>`, plus `Accept: application/json`.
3. `POST /api/v1/auth/logout` deletes that token.

Roles: `user` (a member, sees and changes only their own data) and `admin` (everything under `/api/v1/admin`).
A blocked member (`profiles.is_active = false`) is refused at login and every token of theirs stops working at once.

## Limits

| Where | Limit |
|---|---|
| Register, login | `AUTH_RATE_LIMIT` per minute per IP (5) |
| Resend verification | 6 per minute |
| Contact form | 10 per minute |
| Open a support ticket | 10 per minute |
| Send a chat message | 30 per minute per member |
| Every private route | 60 per minute per member |

## Security notes

- Passwords are hashed (bcrypt). Mass assignment is closed: `role`, `is_active`, `plan`, `email` and ids can not be set through normal requests.
- Text fields are stripped of HTML tags on input; chat messages are stored as typed and must be shown as plain text.
- Other members' profiles never include `email` or `phone`.
- SQL and values are never returned or logged (see [docs/ERROR_FORMAT.md](docs/ERROR_FORMAT.md)).

## Project layout

```
app/Http/Controllers/Api/V1/          member and public controllers (Admin/ for admin ones, Auth/ for login)
app/Http/Requests/                    validation (Form Requests)
app/Http/Resources/                   JSON shapes (API Resources)
app/Http/Middleware/                  EnsureRole, EnsureAccountActive, ApiErrorFormat
app/Models/                           Eloquent models and relationships
app/Support/                          Chat rules, audit log, profile completeness, error helpers
app/Console/Commands/                 rishtahub:import, rishtahub:make-admin
database/migrations/                  tables
database/seeders/                     LiveContentSeeder (+ data/live_content.json)
routes/api.php                        every route
tests/Feature/                        feature tests
docs/                                 API.md, ERROR_FORMAT.md
```

## Deployment

Step by step guide, scripts and the go-live checklist: [docs/DEPLOYMENT.md](docs/DEPLOYMENT.md).
Short version: `APP_DEBUG=false`, production `.env` (see `.env.production.example`), `./deploy/deploy.sh`
(runs migrations and `php artisan optimize`), nginx or Apache pointing at `public/`, a cron job for the scheduler.
