# VizBill ISP Pro

Laravel 12 serves the dashboard and hotspot voucher portal through Inertia.js and React. The dashboard uses the existing stylesheet and its feature modules still call `api.php`. Billing, native PHP sessions, tenant routing, and RADIUS integration continue to use the existing application services and database schema.

The customer portal, reseller portal, SaaS registration, payments, and print views still use their existing PHP entry points.

## Local development

Run from the project directory with PHP 8.2 or later, Composer, and Node.js 22.12 or later.

```sh
composer install
npm ci
npm run build
php artisan serve
```

On XAMPP, `http://localhost/exbillradius/` also works with Apache rewrite rules and `.htaccess` enabled. Run `npm run dev` to develop the React pages with hot reload. The production web root is `public/`. Include the generated `public/build/` directory when deploying.

## Upgrading an existing installation

Install the Composer dependencies and keep your existing database configuration. Copy any existing branding uploads from `assets/uploads/branding/` into `public/assets/uploads/branding/`. Copy payment and SaaS proof uploads from `uploads/` into `public/uploads/`, retaining the relative filenames stored in the database.

For a live FreeRADIUS deployment, set `NEXABILL_DB_DRIVER=mysql` in the web server and cron environments. Configure both applications to use the same RADIUS tables. The commands `php cron_billing.php` and `php cron_worker.php` still run from the project directory.
