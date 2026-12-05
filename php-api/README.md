# Isitonlineornot PHP API (VPS)

This package replaces the app's runtime database, authentication, file storage, and server functions with a PHP 8.2+ API and MySQL/MariaDB. PayPal and Razorpay remain the payment services. The PHP API is designed to share the app's domain under `/api` so browser sessions use secure same-origin cookies.

## Server requirements

- PHP 8.2+ with `pdo_mysql`, `curl`, `openssl`, `fileinfo`, and sessions enabled.
- MySQL 8+ or a compatible MariaDB release.
- Composer, HTTPS, and cron access.
- Outbound HTTPS to your SMTP server, PayPal, Razorpay, and the websites being monitored.

## Install

1. Create an empty MySQL database and a user with rights to that database. Import the schema into that database with `mysql -u DB_USER -p DB_NAME < database/schema.sql` (replace `DB_USER` and `DB_NAME` with your values).
2. Copy `.env.example` to `.env`, set the database values, and set `APP_URL` to the final HTTPS website origin. Keep `.env` private and set `SESSION_COOKIE_SECURE=true` in production.
3. From this folder, run `composer install --no-dev --classmap-authoritative`.
4. Create the first administrator from a private SSH terminal with `php bin/create-admin.php`. Use a unique password of at least 12 characters.
5. Copy the React production build into the web document root and place this `php-api` folder beside it. Apply `deployment/apache-root.htaccess` as the document-root `.htaccess`, or adapt `deployment/nginx.conf.example` for your PHP-FPM socket and paths.
6. Make `storage/uploads` writable by the PHP-FPM user. It stores only validated image files; do not make the entire API source folder public.
7. Sign in, then configure Gmail SMTP and payment credentials in Admin → Settings. SMTP is needed to deliver signup verification, reset links, alerts, and renewal reminders.
8. Use a valid TLS certificate before enabling live payment credentials.

## Local development

With Composer dependencies installed and `.env` configured, start PHP in one terminal:

```sh
php -S 127.0.0.1:8001 -t public public/index.php
```

Then start Vite with `npm run dev`. Vite forwards `/api` requests to PHP. Keep `SESSION_COOKIE_SECURE=false` in the local PHP `.env` when using plain HTTP. If PHP is not installed on the developer machine, the React preview can still compile, but API sign-in/data actions cannot run until a PHP server is available.

## Scheduled jobs

Run website checks every minute and subscription maintenance once daily. Example cron entries (replace `/path/to/php-api` with the installed directory):

```cron
* * * * * /usr/bin/php /path/to/php-api/cron/monitor-websites.php >> /var/log/isitonline-monitor.log 2>&1
15 2 * * * /usr/bin/php /path/to/php-api/cron/check-subscriptions.php >> /var/log/isitonline-subscriptions.log 2>&1
```

The monitor records each check, sends email only when status changes, retries HEAD responses blocked with 403 using GET, and rejects private/local addresses to prevent server-side request forgery. The subscription job suspends expired plans and records each reminder before sending, preventing duplicate reminder emails.

## API areas

- `GET /api/health`, `GET /api/auth/session`
- `POST /api/auth/signup`, `/login`, `/logout`, `/forgot-password`, `/reset-password`, `/change-password`
- `GET /api/auth/verify?token=...`
- `GET|POST|PATCH|DELETE /api/data/{collection}` for the app's allowed data collections; access and roles are checked server-side.
- `POST /api/functions/{name}` for website checks, manual monitoring, SMTP testing, and PayPal/Razorpay order verification.
- `POST /api/uploads`, `GET /api/uploads/{generated-image-name}` for administrator image uploads.

Write requests require the CSRF token returned by `/api/auth/session`; the browser API client adds it automatically. Roles and record ownership are enforced in PHP, not trusted from browser-supplied user IDs. Payment totals are computed from the server plan catalog, provider signatures/status/amount are verified, and payment rows transition from pending only once.

## Bringing existing app data

Before cutover, export the app tables as CSV files named after their table (`profiles.csv`, `user_roles.csv`, `user_subscriptions.csv`, `websites.csv`, `activity_logs.csv`, `payments.csv`, `site_settings.csv`, and the settings tables). Store the exports in a private folder on the VPS and import with:

```sh
php bin/import-csv.php /private/path/to/export
```

The importer creates replacement login records from `profiles.csv` and imports the available app data. Supabase authentication password hashes are not included in the accessible project data, so imported users receive an unknown random password and must use **Forgot password** to set a new one. Check settings, upload/image URLs, payment records, and row counts before changing DNS or shutting down the old service. Never place exports or secrets under a public web directory.

## Deployment and recovery

The code package does not connect to or alter the existing Cloud database. Back up the current tables and assets before import, test with PayPal sandbox and Razorpay test credentials, verify a reset email and one full payment, then switch the production app to the VPS. Preserve the old service until those checks pass. No private payment, SMTP, or database credentials are included in this package.