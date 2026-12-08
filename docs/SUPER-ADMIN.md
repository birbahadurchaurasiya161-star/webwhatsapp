# Super Admin Panel (Step 12)

Platform चलाने वाली टीम (आप) के लिए अलग panel: `http://localhost:5173/admin`

Business users (owner, agent…) इसमें **नहीं** घुस सकते, भले उनका password सही हो। Dashboard का सारा data Laravel API से असली DB का है; कोई hardcoded / fake आँकड़ा नहीं।

---

## Login

| | |
|---|---|
| URL | `/admin/login` (React) → `POST /api/v1/admin/auth/login` |
| कौन | सिर्फ़ `users.is_super_admin = true`, account active, email verified |
| Local demo | `admin@webwhatsapp.test` (password = `.env` का `SEED_DEMO_PASSWORD`, default `password`; **सिर्फ़ local**) |
| Logout | ऊपर दाएँ "Log out" → `POST /api/v1/auth/logout` |

- Business user admin login करे → वही message `These credentials do not match our records.` मिलता है (कौन admin है, यह पता नहीं चलता)। Audit log में `admin.login_denied` दर्ज होता है।
- 5 गलत कोशिशें → 60 सेकंड lock (normal login वाली ही सुरक्षा)।
- `is_super_admin` किसी form/API से सेट नहीं हो सकता, क्योंकि यह `User::$fillable` में नहीं है। नया admin बनाने के लिए server पर यह command चलाएँ:

```powershell
php artisan tinker --execute="App\Models\User::where('email','you@company.com')->first()->forceFill(['is_super_admin'=>true])->save();"
```

---

## सुरक्षा कैसे काम करती है

```
Request /api/v1/admin/*
  → EnforceTenantContext   (strict: tenant data बंद)
  → auth:sanctum           (login नहीं → 401)
  → super.admin            (EnsureSuperAdmin: super admin नहीं → 403; disabled/unverified → logout + 403)
                           ✔ तभी platform mode: सारे businesses का data पढ़ सकते हैं
  → controller             (हर बदलाव → audit log)
```

- **Platform mode सिर्फ़ `super.admin` middleware के बाद** चालू होता है। आम users की हर request पहले की तरह strict रहती है (Step 11 की tenant isolation ज़रा भी ढीली नहीं हुई; test से साबित)।
- Super admin किसी business का member नहीं, इसलिए tenant APIs (`/contacts`, `/leads`…) पर उसे भी 403 मिलता है।
- React में `/admin/*` के guards सिर्फ़ सुविधा के लिए हैं; असली रोक API पर है।

---

## Features → API

| Feature | Page | API |
|---------|------|-----|
| Dashboard: Total Businesses, Users, Active Subscriptions, MRR, Leads, WhatsApp Accounts, 30 दिन का signup chart, plan-wise subscriptions, नए businesses | `/admin` | `GET /admin/dashboard` |
| Customer management: search (नाम/email/member email), status/plan filter, usage counts | `/admin/businesses` | `GET /admin/tenants` |
| Business detail: owner, subscription, members, usage | `/admin/businesses/:id` | `GET /admin/tenants/{ulid}` |
| Business account status: Activate / Suspend / Cancel (reason ज़रूरी) | detail page | `PATCH /admin/tenants/{ulid}/status` |
| Business का plan बदलना | detail → Change plan | `PATCH /admin/tenants/{ulid}/subscription` |
| Users: search, enable/disable (reason ज़रूरी) | `/admin/users` | `GET /admin/users`, `PATCH /admin/users/{ulid}/status` |
| Plan management: बनाना / बदलना / inactive करना | `/admin/plans` | `GET/POST /admin/plans`, `PATCH /admin/plans/{id}` |
| System settings | `/admin/settings` | `GET/PUT /admin/settings` |
| Audit logs: event, business, user, तारीख filter + before/after | `/admin/audit-logs` | `GET /admin/audit-logs` |

### आँकड़े कैसे गिने जाते हैं
- **Total users** = customer users (super admins नहीं गिने जाते)
- **Active subscriptions** = status `active` (paid)। Trial अलग दिखता है।
- **MRR** = active subscriptions की monthly amount + yearly amount ÷ 12
- **Leads / WhatsApp accounts** = पूरे platform के (soft-deleted नहीं गिने जाते)

### Actions का असर
- **Suspend / Cancel** → उस business के सारे users तुरंत बाहर: login पर 403, और हर tenant API पर 403। Activate करने पर वापस अंदर।
- **User disable** → login बंद, remember-me cookie और API tokens बेकार।
- **Plan की कीमत बदलना** → सिर्फ़ नई subscriptions पर लागू; पुरानी subscriptions की amount वही रहती है (ख़रीद के समय की कीमत)।
- **Plan delete नहीं होता** (पुरानी subscriptions जुड़ी हैं)। उसकी जगह "Active" का tick हटा दें।
- **Change plan** सिर्फ़ record बदलता है; कोई payment नहीं लेता।

---

## System Settings (सच में लागू होती हैं)

| Setting | असर |
|---------|-----|
| Platform name | `GET /api/v1/platform` में |
| Support email | `GET /api/v1/platform` में |
| Allow new business registrations | बंद करने पर `POST /auth/register` → 403 `New registrations are currently closed.` |
| Default plan | नए registration को इसी plan का trial मिलता है (सिर्फ़ active plan चुना जा सकता है) |

"System information" box सिर्फ़ पढ़ने के लिए है: environment, debug, mail driver वगैरह। Production में debug **On** हो या mail driver `log`/`array` हो, तो वह पीले रंग में दिखता है। Passwords, API keys और `APP_KEY` यहाँ **कभी नहीं** दिखते और न ही बदले जा सकते; वो सिर्फ़ server की `.env` में रहते हैं।

---

## Database में बदलाव (क्यों)

**एक नई table: `system_settings`** (`key`, JSON `value`, `updated_by`)।

क्यों: अब तक settings सिर्फ़ `config/` और `.env` में थीं, जिन्हें बदलने के लिए server पर deploy करना पड़ता है। Admin panel से runtime पर बदलने के लिए DB में जगह चाहिए। **किसी मौजूदा table में कोई बदलाव नहीं।** Secrets इस table में नहीं रखे जाते।

Code में पढ़ने का तरीका: `app(SystemSettings::class)->get('default_plan')`। यह cache होता है और save होते ही cache साफ़ हो जाता है।

Migration चलाएँ:

```powershell
cd backend
php artisan migrate
```

---

## Audit log events (admin)

| Event | कब |
|-------|----|
| `admin.login` / `admin.login_denied` | admin login सफल / non-admin ने कोशिश की |
| `admin.tenant.status_changed` | business suspend/activate/cancel (पुराना + नया status + reason) |
| `admin.tenant.subscription_changed` | business का plan बदला |
| `admin.user.status_changed` | user disable/enable (+ reason) |
| `admin.plan.created` / `admin.plan.updated` | plan बना / बदला (सिर्फ़ बदले fields) |
| `admin.settings.updated` | settings बदलीं (पुरानी + नई value) |

Audit logs append-only हैं: update/delete करने पर exception आता है। अगर किसी log में `password`, `token`, `secret`, `credentials` या `api_key` जैसी key हो, तो API उसकी value `••••••` कर देता है।

---

## Tests

`backend/tests/Feature/Admin/SuperAdminPanelTest.php` में 31 tests हैं (datasets समेत):

- Guest → 401, business user → 403: सारे 10 admin endpoints पर
- `is_super_admin` mass assignment से नहीं बदलता
- Admin login: सफल; business user का सही password भी reject; disabled admin reject
- Dashboard के आँकड़े असली DB से (businesses, users, subscriptions, MRR, yearly ÷ 12, leads, WhatsApp)
- Businesses: list, search, status/plan filter, usage counts, detail
- Suspend → owner login नहीं कर सकता, tenant API 403 → activate → फिर से चालू; audit log
- Plan change → plan की उस समय की कीमत; audit log में पहले/बाद
- Users: list (super admin नहीं), disable → login बंद, दूसरे admin को नहीं बदल सकते
- Plans: create/update + validation, unknown features हटते हैं, पुरानी subscription की कीमत नहीं बदलती
- Settings: registration बंद → register 403; default plan → नए signup पर लागू; inactive plan reject
- Audit logs: filters + secrets mask
- Admin request के बाद भी business users की tenant isolation strict

```powershell
cd backend
php artisan test --filter=SuperAdminPanelTest
php artisan test
```

पूरी suite: **171/171 pass**।

---

## आगे के लिए सुझाव (अभी नहीं बना)

- Super admin के लिए **2FA** (columns पहले से `users` table में हैं)
- "Login as business" (impersonation): `audit_logs.impersonator_id` column तैयार है
- Payment gateway से असली billing (अभी plan change सिर्फ़ record है)
