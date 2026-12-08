# Step 7 — Database Implementation

> Step 6 के approved design ([DATABASE.md](DATABASE.md)) को Laravel code में बदला गया:
> migrations, models, relationships, enums, factories, seeders, tests।
> **Schema design में कोई बदलाव नहीं** — जो छोटे implementation फ़ैसले लिए गए, वे नीचे "Design से अंतर" में कारण के साथ हैं।

---

## 1. Commands (क्रम से)

```powershell
cd C:\laragon\www\webwhatsapp\backend
```

**सारी tables बनाना:**
```powershell
php artisan migrate
```

**ज़रूरी data भरना** (permissions, roles, plans + local में demo data):
```powershell
php artisan db:seed
```

**सब मिटाकर नए सिरे से (सिर्फ़ development में!):**
```powershell
php artisan migrate:fresh --seed
```
> ⚠️ `migrate:fresh` सारा data मिटा देता है। Production पर कभी न चलाएँ।

**Tables की स्थिति देखना:**
```powershell
php artisan migrate:status
```
```powershell
php artisan db:show
```
```powershell
php artisan db:table contacts
```

**Tests:**
```powershell
php artisan test
```

---

## 2. बनी Files

### Migrations — `backend/database/migrations/`
FK की वजह से इसी क्रम में चलती हैं (एक file में एक जैसी tables का group):

| File | Tables |
|---|---|
| `2026_12_08_100001_create_tenants_table` | tenants |
| `2026_12_08_100002_add_saas_columns_to_users_table` | users (नए columns) |
| `2026_12_08_100003_create_roles_and_permissions_tables` | permissions, roles, role_permission |
| `2026_12_08_100004_create_tenant_users_table` | tenant_users |
| `2026_12_08_100005_create_subscription_tables` | subscription_plans, subscriptions |
| `2026_12_08_100006_create_teams_and_agents_tables` | teams, agents, agent_team |
| `2026_12_08_100007_create_whatsapp_tables` | whatsapp_accounts, whatsapp_numbers |
| `2026_12_08_100008_create_crm_tables` | contacts, lead_sources, leads |
| `2026_12_08_100009_create_messaging_tables` | conversations, campaigns, messages, campaign_recipients |
| `2026_12_08_100010_create_system_tables` | integrations, webhook_events, audit_logs |

हर migration में `down()` भी है — `php artisan migrate:rollback` से साफ़ वापस जाता है (test किया)।

### Tenancy core
| File | काम |
|---|---|
| `app/Support/Tenancy/CurrentTenant.php` | "अभी कौन-सा tenant" — `set()`, `id()`, `runAs()` |
| `app/Models/Scopes/TenantScope.php` | हर query में `WHERE tenant_id = ?` |
| `app/Models/Concerns/BelongsToTenant.php` | Scope + `tenant_id` अपने-आप भरना + `tenant()` relation + `withoutTenantScope()` |
| `app/Models/Concerns/HasPublicUlid.php` | `ulid` अपने-आप बनाना + URL में `ulid` से record ढूँढना |
| `app/Providers/AppServiceProvider.php` | CurrentTenant register + development में strict mode |

### Models — `backend/app/Models/` (21)
`Tenant`, `User`, `Role`, `Permission`, `TenantUser`, `SubscriptionPlan`, `Subscription`, `Contact`, `Lead`, `LeadSource`, `Campaign`, `CampaignRecipient`, `WhatsappAccount`, `WhatsappNumber`, `Conversation`, `Message`, `Team`, `Agent`, `Integration`, `WebhookEvent`, `AuditLog`

### Enums — `backend/app/Enums/` (23)
हर status column के लिए एक PHP Enum, जैसे `ConversationStatus::Open`। Model पर cast लगा है, इसलिए `$conversation->status` string नहीं, enum मिलता है — गलत value लिखना नामुमकिन। `ConversationStatus::values()` से validation list।

### Factories — `backend/database/factories/` (10)
Tests और demo data के लिए नकली records। हर factory related records **उसी tenant** में बनाती है (cross-tenant link कभी नहीं)।

### Seeders — `backend/database/seeders/`
| Seeder | क्या भरता है | कब |
|---|---|---|
| `PermissionSeeder` | 34 permissions (13 groups) | हमेशा |
| `RoleSeeder` | 4 system roles + permissions | हमेशा |
| `SubscriptionPlanSeeder` | Starter ₹999 · Growth ₹2,499 · Pro ₹4,999 | हमेशा |
| `DemoDataSeeder` | Demo tenant, 3 users, trial subscription, Support team, agent | **सिर्फ़ local** |

सभी seeders दोबारा चलाने पर duplicate नहीं बनाते (`updateOrCreate`)।

**Roles और permissions:**
| Role | Permissions | मुख्य फ़र्क |
|---|---|---|
| Owner | 34 (सब) | Billing + workspace delete |
| Admin | 32 | Billing बदलना / workspace delete नहीं |
| Manager | 23 | Contacts, leads, campaigns, inbox, teams, reports |
| Agent | 8 | सिर्फ़ assigned chats + contacts/leads देखना-बदलना |

**Demo login (सिर्फ़ local):** password = `backend/.env` में `SEED_DEMO_PASSWORD` (खाली हो तो seeder का default)
| Email | Role |
|---|---|
| `admin@webwhatsapp.test` | Platform super admin |
| `owner@demo.test` | Demo Company — Owner |
| `agent@demo.test` | Demo Company — Agent |

> Login screen अगले steps (Auth) में बनेगी।

---

## 3. Multi-tenancy कैसे काम करता है

```php
use App\Support\Tenancy\CurrentTenant;

app(CurrentTenant::class)->set($tenant);   // (आगे middleware यह करेगा)

Contact::all();                    // सिर्फ़ इसी tenant के contacts
Contact::find($otherTenantsId);    // null — दूसरे tenant का record ID से भी नहीं मिलता
Contact::create(['phone' => '+919876543210']);   // tenant_id अपने-आप भर जाता है

Contact::withoutTenantScope()->count();   // सारे tenants — सिर्फ़ super admin / system jobs
```

| Model | Tenant scope | क्यों |
|---|---|---|
| ज़्यादातर (Contact, Lead, Message …) | ✅ `BelongsToTenant` | Tenant data |
| `AuditLog` | ✅ | Tenant को सिर्फ़ अपने logs; platform logs (NULL) कभी नहीं |
| `Role` | ❌ — `Role::availableTo($tenant)` | Scope system roles (tenant_id NULL) छुपा देता |
| `TenantUser` | ❌ | User के "सारे workspaces" दिखाने हैं |
| `WebhookEvent` | ❌ | आते समय tenant पता नहीं होता; system jobs process करते हैं |
| `Tenant`, `User`, `Permission`, `SubscriptionPlan` | ❌ | Global tables |

---

## 4. Verification के नतीजे (8 Dec 2026)

| जाँच | नतीजा |
|---|---|
| `migrate:fresh --seed` | ✅ 14 migrations + 4 seeders, कोई error नहीं |
| Tables | ✅ design की सभी 23 tables, सब `utf8mb4_unicode_ci` |
| `tenant_id` | ✅ 14 tenant tables में NOT NULL; roles/webhook_events/audit_logs में NULL allowed |
| `tenant_id` index | ✅ हर table में `tenant_id` से शुरू होने वाला index |
| Foreign keys | ✅ कुल 53 FKs |
| `migrate:rollback --step=10` | ✅ सब हटा, `users` अपने पुराने 8 columns पर लौटी |
| Seeder दो बार | ✅ कोई duplicate नहीं (34 perms, 4 roles, 3 plans) |
| `php artisan test` | ✅ **35 tests, 138 assertions पास** |

### Tests — `backend/tests/Feature/Database/`
- **SchemaTest** — सारी tables, NOT NULL tenant_id, tenant_id indexes, seeders, दोबारा seed
- **TenantIsolationTest** — दूसरे tenant का data पढ़/बदल/मिटा नहीं सकते; tenant_id अपने-आप; tenant न हो तो save fail; same phone दो tenants में OK, एक में नहीं; platform audit logs छुपे; tenant delete → उसका data delete
- **ModelBehaviourTest** — ULID; default lead sources; token/credentials encrypted + hidden; relationships; duplicate `wa_message_id` रुकना; webhook से tenant पहचान; 24h window; agent↔team; roles + permissions; super admin mass-assignment सुरक्षा; audit log append-only

---

## 5. Design से अंतर (कारण सहित)

Database **schema (tables, columns, types, keys) बिल्कुल approved design जैसा है।** सिर्फ़ ये implementation फ़ैसले:

| # | क्या | क्यों |
|---|---|---|
| 1 | 23 tables 10 migration files में (हर table की अलग file नहीं) | एक जैसी tables साथ में — पढ़ना आसान, FK क्रम साफ़। Schema पर कोई असर नहीं |
| 2 | `agent_team.created_at` का default = current time | Design में सिर्फ़ "TIMESTAMP" था; default से pivot जोड़ते समय समय अपने-आप भरता है |
| 3 | `users.ulid` पहले nullable, फिर पुराने rows भरकर NOT NULL | अगर `users` में पहले से rows हों तो migration fail न हो। आख़िरी हालत design जैसी (NOT NULL UNIQUE) |
| 4 | `is_super_admin` और `current_tenant_id` mass-assignable नहीं | सुरक्षा: कोई form/API से खुद को super admin न बना सके या दूसरे tenant पर switch न कर सके |
| 5 | `Role`, `TenantUser`, `WebhookEvent` पर tenant scope नहीं | ऊपर section 3 में कारण |
| 6 | Laravel के `DatabaseSeeder` से `WithoutModelEvents` हटाया | हमारे models events पर चलते हैं (ULID, tenant_id, default lead sources) |
| 7 | Tests में `RefreshDatabase` चालू | हर test साफ़ `webwhatsapp_testing` database पर — असली data सुरक्षित |
| 8 | Development में `Model::shouldBeStrict()` | N+1 queries, गलत field भरना, गायब attribute पढ़ना — तुरंत error, बाद में bug नहीं |

---

## 6. Problems & Solutions

| Problem | हल |
|---|---|
| `SQLSTATE[23000] ... tenant_id cannot be null` | Current tenant सेट नहीं और `tenant_id` भी नहीं दिया — यह जान-बूझकर रोका गया है |
| `Attempted to lazy load [relation]` | Strict mode: पहले `->load('relation')` या `->with('relation')` करें |
| `Add [field] to fillable property` | Field model के `#[Fillable]` में नहीं है |
| `migrate` पर FK error | Migrations क्रम से चलनी चाहिए; `php artisan migrate:fresh` (सिर्फ़ dev) |
| Tests में database error | `webwhatsapp_testing` database बना है? (Step 3) + Laragon MySQL चालू |
