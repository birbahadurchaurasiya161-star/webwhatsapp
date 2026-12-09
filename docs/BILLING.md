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
3. **Money** (`subscription_orders`). Every paid plan, renewal or upgrade starts as an order. **There is no payment gateway yet**, so a paid plan becomes active only when a super admin confirms that payment was received and enters its reference (bank transfer, UPI and so on). The app never shows a plan as paid on its own. A Razorpay or Stripe webhook can later mark orders paid through the same `SubscriptionService::markPaid()`.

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
