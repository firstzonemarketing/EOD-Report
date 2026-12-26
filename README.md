# Daily Activity Reporting System

The portal uses the existing Next.js and React interface with a Laravel 12 API and MySQL or MariaDB. Admins manage projects and employees and review weekly reports. Employees see their own daily and weekly records, approval history, and assigned projects. Accounts are issued by an administrator.

## First Zone Marketing on this machine

The provisioned workspace uses the `first_zone_marketing` database on the workspace's loopback-only XAMPP MariaDB instance, at port 33306. The existing XAMPP databases remain separate. On a later restart, run `powershell -File scripts/start-local-db.ps1` from the project root, then start Laravel and Next.js as described below. The current `backend/.env` already points to this database. The built portal can also run on port 8001 from the project root with the following commands.

```powershell
$env:NEXT_PUBLIC_API_BASE_URL = '/api'
npm run build
php -S localhost:8001 -t out scripts/serve-local.php
```

Sign in as `firstzonemarketing` using the initial password in the private local file `.env.first-zone-marketing-login`. Keep the file private. To reset the account, run `php artisan portal:account admin@firstzonemarketing.test` from `backend/` and enter the replacement password at the prompt.

## Project layout

| Path | Purpose |
| --- | --- |
| `app/`, `components/`, `lib/` | Next.js pages, portal UI, REST client and reporting calculations |
| `backend/routes/web.php` | REST routes with Laravel session and CSRF middleware |
| `backend/app/` | Controllers, validation, models, account provisioning, and workflow logic |
| `backend/database/` | Schema migrations and optional starter setting |
| `docs/API.md` | Endpoints, request and response examples |
| `tests/`, `backend/tests/` | Frontend domain and Laravel workflow verification |

## Local setup on Windows with XAMPP

Install Node.js 22, Composer 2, and PHP 8.2 or newer with Argon2id support, PDO MySQL, Fileinfo, Mbstring, OpenSSL, and the other extensions reported by Composer. Start MySQL in the XAMPP Control Panel and create an empty database in phpMyAdmin or the MySQL shell.

```sql
CREATE DATABASE daily_activity CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

From the project root, copy the examples on a fresh installation. If an environment file already exists, update its values in place. Set the XAMPP MySQL port and credentials in `backend/.env`.

```powershell
Copy-Item .env.example .env.local
Set-Location backend
Copy-Item .env.example .env
composer install
php artisan key:generate
php artisan migrate
```

For a **new workspace**, create the first administrator and optionally seed the week-start setting. The account command prompts for the password without echoing it.

```powershell
php artisan portal:account admin@example.com --username=workspaceadmin --create-admin
php artisan db:seed
```

Sign in as `workspaceadmin` or with the account email and the password you entered. Passwords are stored as hashes in the local database. If this Laravel database already contains an account, keep its database and application key when updating the project.

Start Laravel in `backend/`. For image and video uploads, set `upload_max_filesize=25M` and `post_max_size=27M` in the active PHP configuration and make sure PHP's `upload_tmp_dir` is writable. A local PHP server can use the equivalent `-d` flags.

```powershell
php artisan serve --host=localhost --port=8000
```

In a second terminal at the project root, install and start the frontend.

```powershell
npm ci
npm run dev -- --hostname localhost
```

Open `http://localhost:3000`. The frontend reads `NEXT_PUBLIC_API_BASE_URL` at build time, and Laravel allows the exact browser origin in `PORTAL_FRONTEND_ORIGIN`. Use the same hostname for both local servers. Set `PORTAL_WEEK_START_DAY` and `NEXT_PUBLIC_WEEK_START_DAY` to the same day number, from 0 for Sunday through 6 for Saturday.

## Production deployment

Build the frontend as static HTML, CSS, and JavaScript. Serve it alongside Laravel on the same HTTPS origin when possible. This requires PHP and the web server in production. Node.js is used during the frontend build.

1. Set `NEXT_PUBLIC_API_BASE_URL=/api` and the production week start in the frontend build environment, then run `npm ci` and `npm run build`. Deploy the contents of `out/` into Laravel's public document root, alongside `index.php`. Serve `index.html` before `index.php` for the root URL. Forward API paths to Laravel's front controller. Keep `backend/.env`, `vendor/`, and `storage/` outside the document root.
2. In `backend/.env` set `APP_ENV=production`, `APP_DEBUG=false`, the HTTPS `APP_URL`, the same `PORTAL_FRONTEND_ORIGIN`, `SESSION_SECURE_COOKIE=true`, and credentials for a dedicated database user. Keep the application key stable after initial setup.
3. From `backend/` run `composer install --no-dev --prefer-dist --optimize-autoloader`. Generate `APP_KEY` only for a new installation. Run `php artisan migrate --force`, then provision the first administrator for a new database. Run `php artisan optimize` after configuration.
4. Grant PHP write access to `storage/` and `bootstrap/cache/`. Back up MariaDB/MySQL and `storage/app/private` together. Uploaded attachments are delivered through authenticated routes from private storage.
5. Verify `/up`, sign-in, a protected API request, and uploads over HTTPS. For separate frontend and API origins, use hosts under the same site, set the exact frontend origin in Laravel, and set the full HTTPS API URL before building the frontend.

For Hostinger, use a plan with compatible PHP, SSH or an equivalent deploy shell, and MySQL/MariaDB. On Apache or LiteSpeed, the supplied public `.htaccess` routes API requests to Laravel. Use `backend/public` as the document root when your plan supports it. With a fixed `public_html`, move only the contents of `backend/public` and `out/` into `public_html`. Keep the rest of Laravel in a sibling directory and update the three application-relative paths in the deployed `index.php` to point there. For example, replace its `__DIR__.'/../storage/`, `__DIR__.'/../vendor/`, and `__DIR__.'/../bootstrap/` prefixes with `__DIR__.'/../backend/storage/`, `__DIR__.'/../backend/vendor/`, and `__DIR__.'/../backend/bootstrap/`. [Hostinger PHP framework support](https://www.hostinger.com/support/which-programming-languages-and-frameworks-are-supported-at-hostinger/) · [Hostinger Laravel deployment layout](https://www.hostinger.com/support/6152127-how-to-deploy-laravel-8-at-hostinger/)

The detailed record lists support pagination, search and filters. The dashboard uses a single scoped snapshot for the existing charts, filters, weekly summaries and CSV export. Workflow mutations serialize on a database row so duplicate reports, overlapping time entries, and concurrent approval changes are checked within the same transaction. For higher traffic, measure snapshot size and mutation lock contention with production-like data.

## Tests

```powershell
npm test
npm run typecheck
npm run build
Set-Location backend
php artisan test
```

For the real HTTP workflow test, start Laravel against a **disposable** MariaDB database, migrate it and issue a password for a test administrator. Set `PORTAL_TEST_DISPOSABLE=1`. Run `node tests/laravel-workflow.cjs <path-to-credentials.json>` from the project root. The private credentials file contains `username` and `password` (or `email` and `password`). `PORTAL_TEST_API` and `PORTAL_TEST_ORIGIN` override the local defaults. `PORTAL_TEST_VIDEO` optionally points to a WebM file to verify video replacement and byte-for-byte retrieval. The HTTP test creates reports and accounts in the test database.

See [verification results](docs/VALIDATION.md).
