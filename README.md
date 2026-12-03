# Call Force AI · Operations console

An internal admin workspace for a fictional AI calling platform. The isolated project uses Laravel 12, PHP 8.2+ (compatible with PHP 8.4), MySQL, React 19, TypeScript, Vite, and Stripe Checkout test mode. Demo organizations, agents, calls, and contact lists are fake.

## Setup

1. Install PHP 8.2+ with `pdo_mysql`, Composer, Node 20+, and MySQL. Create a database: `CREATE DATABASE call_force_ai;`
2. From this folder, install PHP dependencies: `composer install`
3. Copy the sample configuration: `copy .env.example .env` (PowerShell) or `cp .env.example .env`
4. Configure the local MySQL database in `.env`, then generate the application key: `php artisan key:generate`
5. Install frontend dependencies: `npm install`
6. Create the schema and demo data: `php artisan migrate --seed`
7. Build the React app: `npm run build`
8. Start the web server: `php artisan serve`
9. In a second terminal, start queued campaign processing: `php artisan queue:work`

Open `http://127.0.0.1:8000`. Configure `STRIPE_SECRET` and `STRIPE_WEBHOOK_SECRET` in `.env` to enable real Stripe test-mode checkout. The webhook endpoint is `/stripe/webhook`.

## Demo logins

Each account uses the seeded demo password `password`:

| Role | Email |
| --- | --- |
| Super Admin | `admin@callforce.test` |
| Finance | `finance@callforce.test` |
| Support | `support@callforce.test` |

## Included workflows

- Session login and API role middleware for Super Admin, Finance, and Support.
- Operations dashboard with organization/agent counts, month-to-date call economics, recent ledger rows, and a six-month revenue/cost chart.
- Organization search, status/feature/date filters, pagination, detail, feature flags, bulk activation/deactivation/soft-delete, and CSV export.
- Agent and package CRUD APIs and paginated/filterable agent directory.
- Finance ledger, organization profit/margin rollups, result filters, and chunked CSV export.
- Stripe Checkout session creation, webhook signature/timestamp verification, purchase matching, encrypted stored gateway secrets, and unique event idempotency.
- CSV/XLSX campaign imports and CSV/XLSX campaign reports, with E.164 validation, duplicate removal, a 1,000-contact limit, active-agent/number checks, queued fake outcomes, pause/resume/stop, and live progress counts.
- Seed dataset: 50 organizations, 200 agents, 20,000 call transactions, three packages, three campaigns, and demo staff users.

## Decisions

- Kept the pre-existing Honeybee marketplace intact and placed this assignment in its own application so the incompatible legacy Laravel 6 frontend and database are not disturbed.
- Used Laravel's database queue and a conservative organization-scoped lock for the fake dialer. This favors duplicate-call prevention and a clear pause/stop path over maximizing simulated parallel throughput.
- Used CSV for contact imports and reports to avoid bringing in a spreadsheet dependency. XLSX upload/export is not included.
- Used Stripe Checkout's hosted test flow. Test keys come from environment configuration or the encrypted `gateway_settings` model; API responses reveal only masked hints.
- Admin TOTP 2FA, audit-log storage/API, and the queued first-of-month finance summary are included.
- The fake dialer never places real calls. Demo values and contact records are generated locally.

## Validation

Run the feature suite with `php artisan test`, check frontend types with `npm run typecheck`, and build assets with `npm run build`. The feature tests cover role restrictions, Stripe webhook idempotency, finance totals, and campaign pause/stop behavior.
