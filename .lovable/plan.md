# Move the app backend to PHP on your VPS

## Result
Replace the app’s Lovable Cloud/Supabase APIs with a self-hosted PHP REST API and MySQL/MariaDB database. The React app will call the new API, and a downloadable package will include the PHP source, database schema, setup guide, and deployment notes. PayPal and Razorpay remain the payment processors; they are external services, not the app backend.

## Coverage
- Authentication, email verification, password reset/change, profiles, and roles.
- User/admin data: websites, subscriptions, payments, activity logs, dashboards, and reports.
- Website checks, scheduled monitoring, status-change email alerts, and subscription expiry reminders.
- Admin settings for SMTP, PayPal, Razorpay, SEO, home page, logos/icons, and injected scripts; uploads stored on the VPS.
- Payment creation and verification, duplicate protection, plan updates, and asynchronous Razorpay payment checks.

## Technical approach
- PHP 8.2+ REST endpoints with PDO and MySQL/MariaDB, a versioned SQL schema, and Composer-managed mail support.
- Same-origin `/api` deployment with secure server sessions, CSRF protection, password hashing, prepared queries, server-side role/ownership checks, and validated uploads.
- Replace frontend Supabase calls with one API client; move recurring monitoring and expiry jobs to VPS cron; remove Supabase client/function/storage dependencies after all flows use PHP.
- Include a documented data-import path for existing tables and a downloadable source ZIP. Existing Supabase password hashes cannot be transferred through the available project access, so existing users will need a password reset or new account during cutover.

## Validation and boundaries
Check API syntax, schema/setup consistency, authentication and authorization paths, payment verification/idempotency logic, and the app’s main user/admin flows. This work prepares the code and migration materials; it cannot install software on your VPS or switch live traffic without your server access and deployment details. Existing Cloud data remains untouched until you perform the migration.