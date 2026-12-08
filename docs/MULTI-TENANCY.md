# Multi-Tenant Security (Step 11)

हर business = एक **tenant**। Contacts, leads, WhatsApp accounts, conversations, integrations — सब पर `tenant_id` है, और एक business दूसरे का data **न देख सकता है, न बदल सकता है**।

> Database architecture में **कोई बदलाव नहीं** किया गया — Step 6 का schema (हर tenant-owned table पर `tenant_id`) पहले से सही था। Step 11 में सिर्फ़ code-level सुरक्षा की परतें जोड़ी गईं। WhatsApp accounts और integrations में `ulid` column नहीं है, इसलिए उनके URLs में numeric id है — फिर भी दूसरे tenant की id खोलने पर 404 मिलता है।

---

## सुरक्षा की 6 परतें (Defense in depth)

एक परत में bug हो तब भी अगली परत data बचाती है।

| # | परत | File | क्या करती है |
|---|------|------|-------------|
| 1 | **Fail-closed context** | `app/Http/Middleware/EnforceTenantContext.php` | हर API request "strict mode" में शुरू होती है। अगर किसी route पर `tenant` middleware लगाना भूल गए → queries **0 rows** लौटाती हैं (सारे tenants का data कभी नहीं)। Request के बाद context साफ़। |
| 2 | **Tenant Middleware** | `app/Http/Middleware/SetCurrentTenant.php` | Login user की **active membership** जाँचता है, tenant trialing/active होना चाहिए। `X-Tenant` header आए तो membership से verify। Request से `tenant_id` **हटा देता है**। |
| 3 | **Tenant Context + Tenant-aware queries** | `app/Support/Tenancy/CurrentTenant.php`, `app/Models/Scopes/TenantScope.php` | हर model query में अपने-आप `WHERE tenant_id = ?` लगता है। Route model binding भी scoped है → दूसरे tenant का record = **404**। |
| 4 | **Tenant Policies** | `app/Policies/*Policy.php` | Record का tenant दोबारा जाँच (बाहरी → 404) + role permission (नहीं है → 403)। |
| 5 | **Tenant-aware validation** | `app/Support/Tenancy/TenantRule.php`, `app/Rules/ActiveTenantMember.php` | Client से आई IDs (contact, team, lead source, user) सिर्फ़ current tenant में ही valid। Phone unique सिर्फ़ tenant के अंदर। |
| 6 | **Model guard** | `app/Models/Concerns/BelongsToTenant.php` | दूसरे tenant में record बनाना या `tenant_id` बदलना → `TenantViolation` exception। |

### Request का सफ़र

```
Browser ──► EnforceTenantContext (strict ON, कुछ नहीं दिखेगा)
        ──► auth:sanctum (कौन है?)
        ──► verified
        ──► tenant (membership check → CurrentTenant = Business A, tenant_id input से हटाया)
        ──► SubstituteBindings (/contacts/{ulid} → सिर्फ़ A में ढूँढा, नहीं मिला → 404)
        ──► Controller → Gate::authorize (policy: tenant + permission)
        ──► FormRequest (TenantRule: B की IDs → 422)
        ──► Model save (BelongsToTenant: tenant_id = A, ज़बरदस्ती)
        ──► Response (Resource: tokens/credentials कभी नहीं)
        ──► terminate: context साफ़
```

---

## Frontend से आया `tenant_id` — कभी भरोसा नहीं

- Body या query string में `tenant_id` भेजो → middleware उसे **हटा देता है**; record हमेशा user के current tenant में बनता है।
- Workspace चुनने का एक ही तरीका: `X-Tenant: <tenant ulid>` header (optional)।
  - User उस tenant का **active member** हो → उसी workspace में काम।
  - Member नहीं / invited only / गलत ulid → **403** `You do not have access to this workspace.`
- Header न हो → user का saved `current_tenant_id` (वो भी membership से verify होता है)।

---

## Roles और permissions

Permission हमेशा **current tenant वाली membership के role** से आती है। Priya, Business B में owner है पर Business A में agent है, तो A में उसे सिर्फ़ agent वाले permissions मिलेंगे (test से साबित)।

| Resource | Endpoint | Permission |
|----------|----------|-----------|
| Contacts | `GET/POST/PATCH/DELETE /api/v1/contacts` | `contacts.view/create/update/delete` |
| Leads | `GET/POST/PATCH/DELETE /api/v1/leads` | `leads.view/create/update/delete` |
| WhatsApp accounts | `GET /api/v1/whatsapp-accounts` | `whatsapp.view` |
| Conversations | `GET /api/v1/conversations` | `inbox.view_all` (सब) या `inbox.view_assigned` (सिर्फ़ अपनी assigned chats) |
| Integrations | `GET /api/v1/integrations` | `integrations.manage` |

- Permission नहीं → **403** `You do not have permission to perform this action.`
- Record दूसरे tenant का या agent को assigned नहीं → **404** (record के होने तक का पता नहीं चलता)।
- WhatsApp `access_token` और integration `credentials` कभी API response में नहीं आते (सिर्फ़ `has_credentials: true/false`)।

---

## नया tenant-owned feature जोड़ते समय checklist

1. Table पर `tenant_id` (FK + index), model पर `use BelongsToTenant;`
2. Route `auth:sanctum` + `verified` + `tenant` group के **अंदर**।
3. Policy `TenantPolicy` से extend करें, controller में `Gate::authorize(...)`।
4. Client से आने वाली हर foreign id पर `TenantRule::exists(...)`; unique पर `TenantRule::unique(...)`।
5. Resource में secrets न डालें।
6. `tests/Feature/Tenancy/BusinessIsolationTest.php` के datasets में नया resource जोड़ें।
7. Queue jobs / commands में (जहाँ HTTP request नहीं) `CurrentTenant::set($tenant)` खुद करें या `withoutTenantScope()` + explicit `where('tenant_id', …)` लिखें।

---

## Tests — "Business A, Business B का data access नहीं कर सकता"

File: `backend/tests/Feature/Tenancy/BusinessIsolationTest.php` (35 tests)

Setup: **Ravi Shop** (Ravi owner, Amit agent) और **Priya Store** (Priya owner) — दोनों के पास contact, lead, WhatsApp account + number, conversation, integration, team।

| साबित क्या होता है | Result |
|-------------------|--------|
| पाँचों resources की list में सिर्फ़ अपना data | ✅ |
| B के record की id खोलो → 404 (पाँचों resources) | ✅ |
| B का contact/lead update या delete → 404, DB unchanged | ✅ |
| Body/query में `tenant_id` = B → record A में ही बना | ✅ |
| `X-Tenant` = B (member नहीं) / garbage / invited only → 403 | ✅ |
| `X-Tenant` = अपना दूसरा workspace → काम करता है | ✅ |
| Lead में B का contact / team / lead source / user → 422 | ✅ |
| Lead को B के contact पर move करना → 422 | ✅ |
| Same phone दो businesses में चलेगा, एक ही business में duplicate → 422 | ✅ |
| WhatsApp token / integration credentials response में नहीं | ✅ |
| Agent: delete → 403, WhatsApp/integrations → 403, सिर्फ़ assigned chats | ✅ |
| Permission current tenant के role से (दूसरे tenant का owner role काम नहीं आता) | ✅ |
| Model level: दूसरे tenant में save / `tenant_id` बदलना → exception | ✅ |
| Policy: scope bypass हो जाए तब भी → 404 | ✅ |
| `tenant` middleware भूले हुए route पर → 0 records (fail closed) | ✅ |
| Request के बाद tenant context साफ़ | ✅ |
| Guest → 401 | ✅ |

चलाने के लिए:

```powershell
cd backend
php artisan test --filter=BusinessIsolationTest
php artisan test
```

Pest datasets इस्तेमाल करने से 35 tests बनते हैं। पूरी suite: **140/140 pass**।
