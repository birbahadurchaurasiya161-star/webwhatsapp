# WebWhatsApp — WhatsApp Business CRM (multi-tenant SaaS)

A multi-tenant CRM built on the **official WhatsApp Cloud API** (no unofficial APIs, no scraping). Every business (tenant) gets its own isolated workspace. Platform owners get a separate, 2FA-protected Super Admin panel.

| Layer | Tech |
|---|---|
| Backend API | Laravel 13 · PHP 8.3 · Sanctum (SPA session) · Reverb (websockets) |
| Frontend | React 19 · TypeScript · Vite · Tailwind CSS 4 |
| Data | MySQL 8 · Redis (queue, cache, locks) |

## Features

- **Auth & teams:** registration with email verification, password reset, roles and permissions, team invites, multiple workspaces per user
- **Leads & contacts:** pipeline, tasks and reminders, CSV import / export, lead sources (Facebook Lead Ads, Instagram, website forms, tracking links)
- **WhatsApp:** account connection, webhooks, messaging, Meta-approved templates, shared team inbox (realtime), rule automations, campaigns
- **Marketing:** Facebook / Instagram / YouTube analytics (real API data only), asset library with license checks, image template editor
- **Billing:** subscription plans with limits and feature access, WebsikhPay UPI payments, invoices, refunds
- **Super Admin:** tenants, users, plans, subscriptions, payment reports, WhatsApp status, system monitoring and logs, audit log, two-factor sign-in

## Repository layout

```
backend/    Laravel API (app/, routes/api.php, tests/)
frontend/   React SPA (src/pages, src/services, src/components)
docs/       Step-by-step docs (Hindi + English) for every module
```

## Run locally (Windows / Laragon)

Full beginner guide: [docs/SETUP-WINDOWS.md](docs/SETUP-WINDOWS.md), [docs/BACKEND-SETUP.md](docs/BACKEND-SETUP.md), [docs/FRONTEND-SETUP.md](docs/FRONTEND-SETUP.md).

```bash
# backend
cd backend
composer install
cp .env.example .env && php artisan key:generate
php artisan migrate --seed          # demo data: local only
php artisan serve                   # http://localhost:8000
php artisan queue:work              # second terminal
php artisan schedule:work           # third terminal (reminders, campaigns, billing)
php artisan reverb:start            # realtime inbox (optional)

# frontend
cd frontend
cp .env.example .env
npm install
npm run dev                         # http://localhost:5173
```

## Tests and checks

```bash
cd backend  && php vendor/bin/pest && vendor/bin/pint --test
cd frontend && npx tsc -b && npx oxlint src && npm run build
```

## Production

Follow [docs/DEPLOYMENT.md](docs/DEPLOYMENT.md) (nginx, supervisor, cron, HTTPS, webhook URLs, backups), then run:

```bash
php artisan app:production-check
```

## Security rules this project follows

- Tenant isolation everywhere — `tenant_id` from the client is never trusted without a membership check
- Secrets live only in the server `.env` (never in git, the frontend or the database); card / UPI details are never stored
- No fake data: message statuses, template approvals, metrics and payments come only from real API / database records
- Super Admin is separate from business accounts: own login, 2FA, idle timeout, optional IP allowlist, full audit log

More: [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md), [docs/MULTI-TENANCY.md](docs/MULTI-TENANCY.md), [docs/SUPER-ADMIN.md](docs/SUPER-ADMIN.md).
