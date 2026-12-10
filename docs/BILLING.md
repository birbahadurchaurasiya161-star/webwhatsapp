# Subscription & Billing (Step 34)

Workspace page: **`/billing`**. Super admin: **`/admin/plans`** (plans) and **`/admin/billing`** (payment requests).

## 1. Architecture

```
                    ┌────────────────────────────┐
                    │ subscription_plans 🌐       │  Free / Basic / Pro / Enterprise
                    │ prices (monthly, yearly),   │  limits (NULL = unlimited)
                    │ limits, features, trial     │  features {campaigns: true, …}
                    └─────────────┬──────────────┘
                                  │
┌──────────────┐   current = ┌────▼────────────────────────┐   ┌───────────────────────────┐
│ tenants 🏢    │──latest────▶│ subscriptions 🏢 (history)  │◀──│ subscription_orders 🏢     │
│ status,       │   row       │ plan, cycle, status,        │   │ payment requests: plan,   │
│ trial_ends_at │             │ trial / period dates,       │   │ cycle, amount, credit,    │
└──────────────┘             │ scheduled change            │   │ status, payment reference │
                             └────┬────────────────────────┘   └───────────────────────────┘
                                  │
                    ┌─────────────▼──────────────┐
                    │ Billing\Entitlements        │  effective plan (handles expiry even
                    │ limit(), usage(), feature() │  when the scheduler is late)
                    └─────────────┬──────────────┘
           ┌──────────────────────┼─────────────────────────┐
     PlanLimits::assert()   'feature:xyz' middleware    billing:process (hourly)
     manual create / import  (writes blocked, reads OK)   trials, renewals, grace, downgrades
```

**Three parts:**
1. **Catalog** (`subscription_plans`). Edited by the super admin. A price change never changes existing subscriptions, because the price is copied into `subscriptions.amount`.
2. **State** (`subscriptions`). One row per plan period or plan change. The tenant's *current* subscription is its latest row. Older rows are history (`canceled` or `expired`, with `ends_at`).
3. **Money** (`subscription_orders`). Every paid plan, renewal or upgrade starts as an order. It becomes paid in one of two ways, both through `SubscriptionService::markPaid()`:
   - **Online (UPI) via WebsikhPay**, when configured: the plan activates automatically after the gateway's status API confirms the payment (section 9).
   - **Manually**: a super admin confirms that payment was received and enters its reference (bank transfer, UPI ID and so on).

   The app never shows a plan as paid on its own.

## 2. Plans

The seeded values are starting points; prices and limits are editable in Super Admin → Plans.

| | Free | Basic | Pro | Enterprise |
| --- | --- | --- | --- | --- |
| Monthly / yearly (INR) | 0 / 0 | 999 / 9,990 | 2,999 / 29,990 | 7,999 / 79,990 |
| Team members | 1 | 3 | 10 | 50 |
| WhatsApp numbers | 1 | 1 | 3 | 10 |
| Contacts | 500 | 5,000 | 50,000 | Unlimited |
| Leads | 250 | 2,500 | 25,000 | Unlimited |
| Campaigns per month | 0 | 10 | 50 | Unlimited |
| Features | WhatsApp inbox, contacts, leads, tasks | + Campaigns, Design editor | + Automation, Integrations (Facebook, Instagram, YouTube), Report export, Custom roles | Everything |
| Trial | — | 14 days | 14 days | 14 days |

**Yearly** pricing equals 10 months (2 months free).

**Legacy plans:** older plans (Starter, Growth) are marked inactive. Existing subscribers keep them until they change plan. Their feature keys are migrated so nothing is switched off for them.

## 3. Rules

**Trial**
- A new workspace gets a 14-day trial of the default plan (`saas.default_plan`, now **pro**).
- **One trial per workspace.**
- When the trial ends without payment, the workspace moves to **Free** automatically. All data is kept.
- A super admin can extend a trial.

**Upgrade** (higher monthly price, or monthly → yearly)
- Creates an order. Its price is the new plan's price minus a **credit for the unused days** of the current paid period. Trials and Free get no credit.
- The new plan starts when the payment is confirmed.

**Downgrade** (lower price, or yearly → monthly)
- **Scheduled for the end of the current paid period.** Paid time is never lost and nothing is refunded.
- During a trial, switching to Free is immediate.
- The scheduled change can be cancelled.

**Renewal**
- With no gateway there is no automatic charge.
- At the end of the period the subscription becomes `past_due`, and a renewal order is created.
- After a **7-day grace period** (`billing.grace_days`) without payment, the workspace moves to Free.

**Orders**
- An order expires after 7 days.
- Only one open order per workspace; a new one cancels the old.

**Over limit after a downgrade**
- Nothing is deleted. Creating more of that item is blocked until usage is back under the limit, and the billing page shows a warning.

## 4. Limits and feature access

| Limit | Enforced at |
| --- | --- |
| Team members | invites (existing check; counts members + pending invites) |
| WhatsApp numbers | connecting a WhatsApp Business Account |
| Contacts | manual create and CSV import (an import stops at the limit and reports the rows skipped) |
| Leads | manual create |
| Campaigns per month | campaign create (counted in the business timezone) |

**Automatically captured customer data is never dropped.** This covers incoming WhatsApp or Instagram messages, Facebook Lead Ads, website forms and automation-created leads. Losing a customer's message or lead would hurt the business more than going over a limit. That data is saved and counted, and the billing page shows the overage.

**Features** are enforced by the `feature:<key>` route middleware:
- **Reads (GET) stay allowed**, so history remains visible after a downgrade.
- **Writes return 403** with `code: feature_not_in_plan`.
- Automations stop running and scheduled campaigns stop sending when their feature is no longer in the plan.

## 5. Database changes (and why)

| Change | Why |
| --- | --- |
| `subscription_plans.max_leads` (nullable) | Requirement 5: plans did not have a lead limit. |
| `subscriptions.scheduled_plan_id`, `scheduled_billing_cycle`, `scheduled_at` | A downgrade waits until the period ends, so the pending change has to be stored. |
| `subscriptions.subscription_order_id` | Links each paid period to the order that paid for it (audit trail). |
| new table `subscription_orders` 🏢 | A paid plan cannot be activated without a payment record. Keeping orders separate keeps money history even when the plan changes, and gives a future gateway one place to write. |

No columns are removed or renamed. Existing data stays valid.

## 6. API

Business (workspace) — `tenant` middleware; the workspace always comes from the signed-in membership, never from the request.

| Method | Path | Permission | What it does |
| --- | --- | --- | --- |
| GET | `/api/v1/billing` | `billing.view` | Current subscription, effective plan, usage, features, plans, open request, last 20 requests, payment instructions |
| POST | `/api/v1/billing/quote` | `billing.manage` | What a plan change would do (switch now / schedule / payment request) and the amount |
| POST | `/api/v1/billing/change` | `billing.manage` | Apply that: Free now, scheduled downgrade, or a payment request |
| DELETE | `/api/v1/billing/scheduled-change` | `billing.manage` | Keep the current plan |
| POST | `/api/v1/billing/orders/{order}/cancel` | `billing.manage` | Cancel an open payment request (other workspaces' requests → 404) |

Super admin — `super.admin` middleware:

| Method | Path | What it does |
| --- | --- | --- |
| GET | `/api/v1/admin/billing/orders` | All payment requests (filter by status, search number / reference / business) |
| POST | `/api/v1/admin/billing/orders/{order}/mark-paid` | Confirm a real payment with method + reference → plan activates |
| POST | `/api/v1/admin/billing/orders/{order}/cancel` | Cancel with a reason (shown to the business) |
| POST | `/api/v1/admin/tenants/{tenant}/extend-trial` | Move a running trial's end date |
| PATCH | `/api/v1/admin/tenants/{tenant}/subscription` | Manual override — now creates a new history row instead of editing the current one |

Every change is written to the audit log (`billing.*`, `admin.billing.*`).

## 7. Screens

- **Billing** (`/billing`) — current plan and dates, open payment request with "How to pay", usage meters, plan cards with a monthly / yearly switch, request history. The sidebar trial box links here.
- **Admin → Payments** (`/admin/payments`) — confirm or cancel requests.
- **Admin → Plans** — lead limit and the new feature keys; `0` means "not included", empty means unlimited.
- **Admin → Settings** — "Payment instructions" (bank / UPI details shown with every request). Not a secret, but do not put passwords or API keys here.

## 8. Upgrading an existing database

`php artisan migrate` then `php artisan db:seed --class=SubscriptionPlanSeeder`.

- New plans (Free, Basic, Enterprise) are created; plans that already exist (for example an older **Pro**) keep the prices and limits the super admin set — the seeder never overwrites them. Their new `max_leads` column starts empty (= unlimited); set it on Admin → Plans if you want a lead limit.
- Starter and Growth become inactive: hidden from new customers, existing subscribers keep them and can renew.
- `SAAS_DEFAULT_PLAN` in `.env` should be `pro` (or any active plan). If the configured plan is inactive, registration falls back to the Free plan instead of failing.
- Add `billing:process` to the scheduler — it is registered in `routes/console.php` (hourly); the server only needs the usual `php artisan schedule:run` cron.

## 9. Online payment (WebsikhPay UPI gateway)

WebsikhPay is our own Indian UPI gateway (live: `https://indexi.site`, local: the `websikhpayment` project). Its API: `POST /api/create-order` and `POST /api/check-order-status` (form fields, `user_token` per merchant). It has **no sandbox and no refund API**, and its callback is **not signed** — the design below follows from that.

When the current mode is configured, the open payment request on `/billing` shows **Pay online (UPI)**. Otherwise only the manual flow is shown.

### Test mode and live mode

```env
WEBSIKHPAY_MODE=test                              # test | live
WEBSIKHPAY_TEST_BASE_URL=http://localhost:8095    # local WebsikhPay
WEBSIKHPAY_TEST_USER_TOKEN=                       # token of a TEST merchant account
WEBSIKHPAY_LIVE_BASE_URL=https://indexi.site
WEBSIKHPAY_LIVE_USER_TOKEN=                       # WebsikhPay dashboard → API Details
```

- Each mode has its **own token**, so test payments never touch the live merchant. Tokens live only in `.env` — never in the database, the API or the UI.
- Every payment row stores the `mode` it was created in, and is always re-checked with that mode's token, even after you switch modes.
- **Test mode is refused when `APP_ENV=production`**, and **live mode needs an `https` URL**. The admin Payments → *Transactions* tab shows the mode and, if online payment is off, why.
- Test payments create `TEST/…` invoices with a "TEST MODE — NOT VALID" watermark. Live invoices use the `INV/…` series.
- Local: WebsikhPay runs on `http://localhost:8095` (Apache vhost). `http://localhost/websikhpayment` prints PHP deprecation notices into the JSON and cannot be used as an API URL.

In WebsikhPay set the **Callback URL** to `{APP_URL}/api/v1/webhooks/websikhpay` (shown on the Transactions tab). The merchant account must have a connected UPI merchant.

### Flow

```
Billing page ── Pay ──▶ POST /billing/orders/{order}/pay (mobile)
                          └─ subscription_payments row (created) → WebsikhPay create-order
                             (order_id = "{order number}-{4 chars}", amount = ceil(₹)) → row pending
                        ◀─ payment_url ── browser goes to the gateway, customer pays with UPI
Gateway ── redirect ──▶ /billing?payment={order} ── POST /billing/orders/{order}/verify
Gateway ── callback ──▶ POST /api/v1/webhooks/websikhpay (order_id)
billing:process (hourly) ── re-checks created/pending payments of the last 2 days
                          all three ─▶ check-order-status (token of the payment's mode)
                             SUCCESS, full amount, order still pending → markPaid() → plan active + invoice
                             SUCCESS but short / order closed / already paid → payment "review"
                             FAILURE → payment "failed" (reason shown to the business)
```

### Rules

- **Webhook verification = the gateway's status API decides.** The callback body and the redirect URL are never trusted. The callback only names the payment to check; an unknown or malformed `order_id` is ignored without calling the gateway. The webhook always answers 200.
- Each **Pay** click creates a new payment row and gateway order (a WebsikhPay link expires after 30 minutes). Payments still open after 2 days are marked failed ("No payment was received at the gateway").
- The gateway takes whole rupees, so an amount with paise is rounded **up**.
- Money that arrives but cannot activate the plan automatically (short amount, request canceled/expired, request already paid) goes to status **review**. A super admin refunds it or activates the plan manually.
- **No card or UPI credentials are stored.** The customer pays on the gateway page. We keep only the gateway order id and the UPI **UTR**. The mobile number is sent to the gateway and not stored.
- Renewal requests (`billing:process` creates them before the period ends) are paid the same way.
- Audit events: `billing.online_payment_started`, `billing.online_payment_paid`, `billing.online_payment_review`.

## 10. Payment history, invoices and refunds

- **Payment history:** every attempt — online or manual — is a `subscription_payments` row (`created → pending → success | failed | review`). Manual confirmations by a super admin create a `manual` payment row. The business sees the last 30 on `/billing`, with failure reasons and refund status.
- **Invoices:** one per paid request, issued inside `markPaid()`. Numbers follow the Indian financial year (April–March) without gaps: `INV/2026-27/000001` (test: `TEST/2026-27/000001`). Seller (Admin → Settings: invoice seller name, address, optional GSTIN) and buyer details are **snapshotted**, so later edits do not change old invoices. No GST is added automatically; the footer says so when no GSTIN is set. PDF via dompdf.
- **Refunds:** WebsikhPay has no refund API, so the money goes back through the gateway dashboard or the bank, and a super admin records it on Payments → *Transactions & refunds*: `pending → processed` (reference required) or `failed`, amount ≤ paid amount. The business sees the status. Audit: `admin.billing.refund_{status}`. Recording a refund does not change the plan — cancel or change it separately if needed.

### Database changes (and why)

- `subscription_payments` — one order can have many attempts (failed, retried, double-paid), and each needs its own status, mode, UTR and refund state. Keeping this on `subscription_orders` would lose history.
- `invoices` — an invoice is a legal document with its own gapless number and frozen seller/buyer data, so it cannot be computed from the order on the fly.

### API

| Method | Path | Who | What it does |
| --- | --- | --- | --- |
| POST | `/api/v1/billing/orders/{order}/pay` | `billing.manage` | `{mobile}` (10 digits) → `{payment_url, mode}` |
| POST | `/api/v1/billing/orders/{order}/verify` | `billing.view` | Ask the gateway now → `result`: `paid`, `pending`, `failed`, `not_found` or `needs_review` |
| GET | `/api/v1/billing/invoices/{invoice}/pdf` | `billing.view` | Invoice PDF (own workspace only) |
| POST | `/api/v1/webhooks/websikhpay` | public (60/min per IP) | Gateway callback; always answers 200 |
| GET | `/api/v1/admin/billing/payments` | super admin | All payments (filters: status, refund_status, mode, search) + gateway status |
| POST | `/api/v1/admin/billing/payments/{payment}/refund` | super admin | `{status, amount, reference?, reason}` |
| GET | `/api/v1/admin/billing/invoices/{invoice}/pdf` | super admin | Any invoice PDF |

`GET /api/v1/billing` also returns `online_payment: {enabled, mode, mobile}`, `payments` and `invoices`.

Code: `App\Services\Billing\Gateways\WebsikhPay` (HTTP client), `App\Services\Billing\OnlinePayments` (rules), `App\Services\Billing\Invoices`, view `resources/views/billing/invoice.blade.php`. Tests: `tests/Feature/Billing/OnlinePaymentTest.php`.
