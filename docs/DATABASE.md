# Step 6 — MySQL Database Architecture (Design)

> Multi-tenant WhatsApp CRM SaaS के लिए पूरा database design।
> **अभी सिर्फ़ design है — migrations approval के बाद बनेंगी।**
> Database: MySQL 8.4 · Charset `utf8mb4` · Collation `utf8mb4_unicode_ci` · Engine InnoDB

---

## 0. पूरे database के नियम (Conventions)

| नियम | मतलब / क्यों |
|---|---|
| **Primary key** | हर table में `id BIGINT UNSIGNED AUTO_INCREMENT` — तेज़ joins, कम जगह |
| **Public ID (`ulid`)** | जो records API/URL में दिखते हैं उनमें `ulid CHAR(26) UNIQUE` भी। URL में `/contacts/01JF8X…` दिखेगा, `/contacts/5` नहीं — ताकि कोई ID बदल-बदलकर दूसरों का data न खोज सके |
| **`tenant_id`** | हर tenant-data table में `tenant_id BIGINT UNSIGNED NOT NULL` → FK `tenants.id` + हर index की शुरुआत `tenant_id` से |
| **Timestamps** | `created_at`, `updated_at` (`TIMESTAMP NULL`); ज़रूरी tables में `deleted_at` (soft delete — गलती से delete हुआ data वापस) |
| **Status columns** | MySQL `ENUM` नहीं, `VARCHAR(20)` + PHP Enum class। नया status जोड़ने के लिए table ALTER नहीं करनी पड़ती |
| **पैसा** | `DECIMAL(12,2)` (कभी FLOAT नहीं) + `currency CHAR(3)` (INR, USD) |
| **Message cost** | `DECIMAL(12,4)` — Meta की per-message कीमत पैसों के हिस्सों में होती है |
| **Phone** | `VARCHAR(20)` E.164 format: `+919876543210` |
| **Secrets** | Tokens/credentials `TEXT` में **encrypted** (Laravel `encrypted` cast) — DB लीक हो तब भी पढ़े नहीं जा सकते |
| **Flexible data** | `JSON` columns (settings, custom attributes, raw payloads) |
| **समय** | सब कुछ **UTC** में सेव; tenant के timezone में सिर्फ़ दिखाते समय बदलना |
| **FK on delete** | Tenant data: `CASCADE` (tenant पूरी तरह मिटाने पर उसका सारा data भी)। Optional links (जैसे assigned agent): `SET NULL` |

### `tenant_id` के 3 प्रकार

| प्रकार | Tables | नियम |
|---|---|---|
| 🌐 **Global** (tenant_id नहीं) | `tenants`, `users`, `permissions`, `subscription_plans` | पूरे platform के लिए एक जैसे |
| 🏢 **Tenant-owned** (tenant_id NOT NULL) | बाकी लगभग सभी | `BelongsToTenant` trait — हर query में अपने-आप `WHERE tenant_id = ?` |
| 🔀 **Mixed** (tenant_id NULL हो सकता है) | `roles`, `webhook_events`, `audit_logs` | NULL = platform-level record (system role / tenant पहचान से पहले आया webhook / super admin का action) |

> **Cross-tenant सुरक्षा:** जब एक table दूसरी को point करती है (जैसे `conversations.contact_id`), तो दोनों का `tenant_id` एक ही होना चाहिए। इसे application में validation + `BelongsToTenant` scope से पक्का करेंगे, और tests लिखेंगे कि Tenant A का record कभी Tenant B से न जुड़ सके।

---

## 1. Tables की सूची

| # | Table | प्रकार | काम |
|---|---|---|---|
| 1 | `tenants` | 🌐 | Company / workspace |
| 2 | `users` | 🌐 | हर इंसान जो login करता है |
| 3 | `roles` | 🔀 | Owner, Admin, Manager, Agent (+ tenant के custom roles) |
| 4 | `permissions` | 🌐 | `contacts.view`, `campaigns.send` … |
| 4a | `role_permission` | pivot | कौन-सा role क्या कर सकता है |
| 5 | `tenant_users` | 🏢 | कौन user किस tenant में किस role से |
| 6 | `subscription_plans` | 🌐 | Starter / Pro / Enterprise |
| 7 | `subscriptions` | 🏢 | किस tenant का कौन-सा plan |
| 8 | `contacts` | 🏢 | ग्राहक / WhatsApp users |
| 9 | `leads` | 🏢 | Sales opportunities |
| 10 | `lead_sources` | 🏢 | Lead कहाँ से आया |
| 11 | `campaigns` | 🏢 | Broadcast messages |
| 11a | `campaign_recipients` | 🏢 | हर contact का campaign delivery status |
| 12 | `whatsapp_accounts` | 🏢 | Meta WhatsApp Business Account (WABA) |
| 13 | `whatsapp_numbers` | 🏢 | WABA के अंदर phone numbers |
| 14 | `conversations` | 🏢 | Contact के साथ chat thread |
| 15 | `messages` | 🏢 | हर message (in/out) |
| 16 | `teams` | 🏢 | Sales team, Support team … |
| 17 | `agents` | 🏢 | Inbox में chat संभालने वाले लोग |
| 17a | `agent_team` | pivot | Agent ↔ Team (एक agent कई teams में) |
| 18 | `integrations` | 🏢 | Shopify, Google Sheets, Razorpay … |
| 19 | `webhook_events` | 🔀 | Meta/payment से आए raw webhooks |
| 20 | `audit_logs` | 🔀 | किसने कब क्या बदला |

**Laravel की मौजूदा tables** (पहले से बनी, वैसी ही रहेंगी): `sessions`, `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`, `password_reset_tokens`, `personal_access_tokens`, `migrations`। `users` table में नए columns जोड़े जाएँगे।

---

## 2. Tables — विस्तार से

> Legend: **PK** = Primary Key · **FK** = Foreign Key · **UQ** = Unique · **IDX** = Index · NN = NOT NULL

### 1. `tenants` 🌐
एक company/workspace। बाकी सारा data इसी से जुड़ा होता है।

| Column | Type | Null | नोट |
|---|---|---|---|
| id | BIGINT UNSIGNED | NN | **PK** |
| ulid | CHAR(26) | NN | **UQ** |
| name | VARCHAR(150) | NN | "Sharma Electronics" |
| slug | VARCHAR(80) | NN | **UQ** — `sharma-electronics` |
| email | VARCHAR(191) | | Billing / contact email |
| phone | VARCHAR(20) | | |
| country_code | CHAR(2) | NN | default `IN` |
| timezone | VARCHAR(64) | NN | default `Asia/Kolkata` |
| currency | CHAR(3) | NN | default `INR` |
| locale | VARCHAR(10) | NN | default `en` |
| status | VARCHAR(20) | NN | `trialing` · `active` · `suspended` · `canceled` — **IDX** |
| trial_ends_at | TIMESTAMP | | |
| settings | JSON | | Business hours, default welcome message … |
| created_at / updated_at / deleted_at | TIMESTAMP | | Soft delete |

**Relationships:** has many → `tenant_users`, `subscriptions`, `contacts`, `leads`, `whatsapp_accounts`, `conversations` … (सब tenant tables)
**Owner कौन?** अलग column नहीं — `tenant_users` में जिसका role `owner` है।

---

### 2. `users` 🌐
हर login करने वाला इंसान। **tenant_id नहीं**, क्योंकि एक user कई tenants में हो सकता है (जैसे agency जो 5 clients संभालती है)।

| Column | Type | Null | नोट |
|---|---|---|---|
| id | BIGINT UNSIGNED | NN | **PK** (मौजूदा) |
| ulid | CHAR(26) | NN | **UQ** (नया) |
| name | VARCHAR(255) | NN | (मौजूदा) |
| email | VARCHAR(255) | NN | **UQ** (मौजूदा) |
| email_verified_at | TIMESTAMP | | (मौजूदा) |
| password | VARCHAR(255) | NN | bcrypt hash (मौजूदा) |
| phone | VARCHAR(20) | | नया |
| avatar_path | VARCHAR(255) | | नया |
| is_super_admin | BOOLEAN | NN | default `false` — Platform owner (आप) — नया |
| current_tenant_id | BIGINT UNSIGNED | | **FK** → `tenants.id` `SET NULL` — अभी चुना हुआ workspace — नया |
| status | VARCHAR(20) | NN | `active` · `disabled` — नया |
| two_factor_secret | TEXT | | 🔒 encrypted — नया |
| two_factor_recovery_codes | TEXT | | 🔒 encrypted — नया |
| two_factor_confirmed_at | TIMESTAMP | | नया |
| last_login_at | TIMESTAMP | | नया |
| last_login_ip | VARCHAR(45) | | IPv6 तक — नया |
| remember_token | VARCHAR(100) | | (मौजूदा) |
| created_at / updated_at / deleted_at | TIMESTAMP | | `deleted_at` नया |

**Relationships:** has many → `tenant_users`; belongs to many → `tenants` (through `tenant_users`); has many → `agents`

---

### 3. `roles` 🔀
| Column | Type | Null | नोट |
|---|---|---|---|
| id | BIGINT UNSIGNED | NN | **PK** |
| tenant_id | BIGINT UNSIGNED | ✅ NULL | **FK** → `tenants.id` `CASCADE`। **NULL = system role** (सभी tenants के लिए) |
| name | VARCHAR(50) | NN | "Sales Manager" |
| slug | VARCHAR(50) | NN | `sales-manager` |
| description | VARCHAR(255) | | |
| is_system | BOOLEAN | NN | `true` = Owner/Admin/Manager/Agent — बदले या मिटाए नहीं जा सकते |
| created_at / updated_at | TIMESTAMP | | |

**UQ:** (`tenant_id`, `slug`)
**System roles (tenant_id = NULL):** `owner`, `admin`, `manager`, `agent`
**Custom roles:** Pro plan में tenant अपने roles बना सकेगा (tenant_id भरा हुआ)।

> MySQL में NULL वाले rows पर UNIQUE लागू नहीं होता — इसलिए system roles की uniqueness seeder + validation से पक्की करेंगे।

---

### 4. `permissions` 🌐
| Column | Type | Null | नोट |
|---|---|---|---|
| id | BIGINT UNSIGNED | NN | **PK** |
| name | VARCHAR(100) | NN | **UQ** — `contacts.view`, `contacts.export`, `campaigns.send`, `billing.manage` |
| group | VARCHAR(50) | NN | `contacts`, `campaigns` … (UI में grouping के लिए) — **IDX** |
| description | VARCHAR(255) | | |
| created_at / updated_at | TIMESTAMP | | |

Permissions code में तय होती हैं (seeder से), tenant इन्हें बना नहीं सकता।

### 4a. `role_permission` (pivot)
| Column | Type | नोट |
|---|---|---|
| role_id | BIGINT UNSIGNED | **PK (part)**, **FK** → `roles.id` `CASCADE` |
| permission_id | BIGINT UNSIGNED | **PK (part)**, **FK** → `permissions.id` `CASCADE` |

**Relationship:** `roles` ⟷ `permissions` = many-to-many

---

### 5. `tenant_users` 🏢
User ↔ Tenant का जोड़ + उस tenant में role।

| Column | Type | Null | नोट |
|---|---|---|---|
| id | BIGINT UNSIGNED | NN | **PK** |
| tenant_id | BIGINT UNSIGNED | NN | **FK** → `tenants.id` `CASCADE` |
| user_id | BIGINT UNSIGNED | NN | **FK** → `users.id` `CASCADE` |
| role_id | BIGINT UNSIGNED | NN | **FK** → `roles.id` `RESTRICT` (role इस्तेमाल में हो तो मिटे नहीं) |
| status | VARCHAR(20) | NN | `invited` · `active` · `suspended` |
| invited_by | BIGINT UNSIGNED | | **FK** → `users.id` `SET NULL` |
| invited_at | TIMESTAMP | | |
| joined_at | TIMESTAMP | | |
| created_at / updated_at | TIMESTAMP | | |

**UQ:** (`tenant_id`, `user_id`) — एक user एक tenant में एक ही बार
**IDX:** (`user_id`) — "मेरे workspaces" list के लिए
**Relationships:** belongs to → `tenants`, `users`, `roles`

---

### 6. `subscription_plans` 🌐
| Column | Type | Null | नोट |
|---|---|---|---|
| id | BIGINT UNSIGNED | NN | **PK** |
| name | VARCHAR(50) | NN | "Pro" |
| slug | VARCHAR(50) | NN | **UQ** — `pro` |
| description | VARCHAR(255) | | |
| price_monthly | DECIMAL(12,2) | NN | 2499.00 |
| price_yearly | DECIMAL(12,2) | NN | 24990.00 |
| currency | CHAR(3) | NN | `INR` |
| trial_days | SMALLINT UNSIGNED | NN | default 14 |
| max_users | INT UNSIGNED | | NULL = unlimited |
| max_contacts | INT UNSIGNED | | |
| max_whatsapp_numbers | INT UNSIGNED | | |
| max_campaigns_per_month | INT UNSIGNED | | |
| features | JSON | | `{"chatbot": true, "api_access": false, "custom_roles": false}` |
| is_active | BOOLEAN | NN | नए signups के लिए दिखे या नहीं |
| sort_order | SMALLINT UNSIGNED | NN | Pricing page पर क्रम |
| created_at / updated_at | TIMESTAMP | | |

---

### 7. `subscriptions` 🏢
| Column | Type | Null | नोट |
|---|---|---|---|
| id | BIGINT UNSIGNED | NN | **PK** |
| tenant_id | BIGINT UNSIGNED | NN | **FK** → `tenants.id` `CASCADE` |
| subscription_plan_id | BIGINT UNSIGNED | NN | **FK** → `subscription_plans.id` `RESTRICT` |
| status | VARCHAR(20) | NN | `trialing` · `active` · `past_due` · `canceled` · `expired` |
| billing_cycle | VARCHAR(10) | NN | `monthly` · `yearly` |
| amount | DECIMAL(12,2) | NN | खरीद के समय की कीमत (plan की कीमत बाद में बदले तो भी सही रहे) |
| currency | CHAR(3) | NN | |
| trial_ends_at | TIMESTAMP | | |
| current_period_start | TIMESTAMP | | |
| current_period_end | TIMESTAMP | | **IDX** — renewal job के लिए |
| canceled_at | TIMESTAMP | | |
| ends_at | TIMESTAMP | | Cancel के बाद access कब तक |
| gateway | VARCHAR(20) | | `razorpay` · `stripe` · `manual` |
| gateway_subscription_id | VARCHAR(191) | | Razorpay/Stripe की ID |
| created_at / updated_at | TIMESTAMP | | |

**IDX:** (`tenant_id`, `status`)
**Relationships:** belongs to → `tenants`, `subscription_plans`। एक tenant की history में कई subscriptions, पर **active एक ही** (application rule)।

---

### 8. `contacts` 🏢
| Column | Type | Null | नोट |
|---|---|---|---|
| id | BIGINT UNSIGNED | NN | **PK** |
| ulid | CHAR(26) | NN | **UQ** |
| tenant_id | BIGINT UNSIGNED | NN | **FK** → `tenants.id` `CASCADE` |
| name | VARCHAR(150) | | WhatsApp profile name या manual |
| phone | VARCHAR(20) | NN | E.164 `+919876543210` |
| wa_id | VARCHAR(32) | | WhatsApp ID (Meta से) |
| email | VARCHAR(191) | | |
| country_code | CHAR(2) | | |
| avatar_path | VARCHAR(255) | | |
| opt_in_status | VARCHAR(20) | NN | `opted_in` · `opted_out` · `unknown` |
| opted_in_at | TIMESTAMP | | |
| opted_out_at | TIMESTAMP | | |
| source | VARCHAR(30) | | `whatsapp` · `import` · `manual` · `api` |
| custom_attributes | JSON | | `{"city": "Delhi", "order_id": "4821"}` |
| owner_user_id | BIGINT UNSIGNED | | **FK** → `users.id` `SET NULL` |
| last_message_at | TIMESTAMP | | |
| created_at / updated_at / deleted_at | TIMESTAMP | | |

**UQ:** (`tenant_id`, `phone`) — एक tenant में एक number एक ही बार; **दूसरे tenant में वही number अलग contact** होगा
**IDX:** (`tenant_id`, `opt_in_status`), (`tenant_id`, `last_message_at`)
**Relationships:** has many → `leads`, `conversations`, `messages`, `campaign_recipients`

> Tags/segments (CRM step में): `tags`, `contact_tag` tables जोड़ेंगे।

---

### 9. `leads` 🏢
| Column | Type | Null | नोट |
|---|---|---|---|
| id | BIGINT UNSIGNED | NN | **PK** |
| ulid | CHAR(26) | NN | **UQ** |
| tenant_id | BIGINT UNSIGNED | NN | **FK** → `tenants.id` `CASCADE` |
| contact_id | BIGINT UNSIGNED | NN | **FK** → `contacts.id` `CASCADE` |
| lead_source_id | BIGINT UNSIGNED | | **FK** → `lead_sources.id` `SET NULL` |
| title | VARCHAR(191) | NN | "50 AC units — bulk order" |
| status | VARCHAR(20) | NN | `new` · `contacted` · `qualified` · `proposal` · `won` · `lost` |
| value | DECIMAL(12,2) | | सौदे की अनुमानित कीमत |
| currency | CHAR(3) | | |
| assigned_user_id | BIGINT UNSIGNED | | **FK** → `users.id` `SET NULL` |
| team_id | BIGINT UNSIGNED | | **FK** → `teams.id` `SET NULL` |
| expected_close_date | DATE | | |
| won_at / lost_at | TIMESTAMP | | |
| lost_reason | VARCHAR(255) | | |
| notes | TEXT | | |
| custom_attributes | JSON | | |
| created_at / updated_at / deleted_at | TIMESTAMP | | |

**IDX:** (`tenant_id`, `status`), (`tenant_id`, `assigned_user_id`)
**Relationships:** belongs to → `contacts`, `lead_sources`, `users` (assigned), `teams`
**एक contact के कई leads** हो सकते हैं (अलग-अलग सौदे)।

---

### 10. `lead_sources` 🏢
| Column | Type | Null | नोट |
|---|---|---|---|
| id | BIGINT UNSIGNED | NN | **PK** |
| tenant_id | BIGINT UNSIGNED | NN | **FK** → `tenants.id` `CASCADE` |
| name | VARCHAR(100) | NN | "Facebook Ads – Diwali" |
| slug | VARCHAR(100) | NN | |
| type | VARCHAR(30) | NN | `whatsapp` · `website` · `facebook_ads` · `instagram` · `import` · `api` · `manual` · `other` |
| is_active | BOOLEAN | NN | |
| created_at / updated_at | TIMESTAMP | | |

**UQ:** (`tenant_id`, `slug`)
**Relationships:** has many → `leads`। नया tenant बनते ही default sources (WhatsApp, Website, Manual) seed होंगे।

---

### 11. `campaigns` 🏢
| Column | Type | Null | नोट |
|---|---|---|---|
| id | BIGINT UNSIGNED | NN | **PK** |
| ulid | CHAR(26) | NN | **UQ** |
| tenant_id | BIGINT UNSIGNED | NN | **FK** → `tenants.id` `CASCADE` |
| whatsapp_number_id | BIGINT UNSIGNED | NN | **FK** → `whatsapp_numbers.id` `RESTRICT` — किस number से भेजना |
| name | VARCHAR(150) | NN | "Diwali Offer 2026" |
| template_name | VARCHAR(512) | NN | Meta approved template |
| template_language | VARCHAR(10) | NN | `en`, `hi` |
| template_variables | JSON | | `{"1": "{{contact.name}}", "2": "40%"}` |
| audience_filter | JSON | | किन contacts को (tags, attributes) |
| status | VARCHAR(20) | NN | `draft` · `scheduled` · `running` · `paused` · `completed` · `failed` · `canceled` |
| scheduled_at | TIMESTAMP | | **IDX** — scheduler इसे देखेगा |
| started_at / completed_at | TIMESTAMP | | |
| total_recipients | INT UNSIGNED | NN | default 0 |
| sent_count / delivered_count / read_count / replied_count / failed_count | INT UNSIGNED | NN | default 0 — report के लिए तैयार गिनती |
| estimated_cost | DECIMAL(12,4) | | |
| created_by | BIGINT UNSIGNED | | **FK** → `users.id` `SET NULL` |
| created_at / updated_at / deleted_at | TIMESTAMP | | |

**IDX:** (`tenant_id`, `status`)

### 11a. `campaign_recipients` 🏢
| Column | Type | Null | नोट |
|---|---|---|---|
| id | BIGINT UNSIGNED | NN | **PK** |
| tenant_id | BIGINT UNSIGNED | NN | **FK** → `tenants.id` `CASCADE` |
| campaign_id | BIGINT UNSIGNED | NN | **FK** → `campaigns.id` `CASCADE` |
| contact_id | BIGINT UNSIGNED | NN | **FK** → `contacts.id` `CASCADE` |
| message_id | BIGINT UNSIGNED | | **FK** → `messages.id` `SET NULL` |
| status | VARCHAR(20) | NN | `pending` · `sent` · `delivered` · `read` · `failed` · `skipped` (opt-out) |
| error_code | VARCHAR(20) | | Meta error code |
| sent_at / delivered_at / read_at / failed_at | TIMESTAMP | | |
| created_at / updated_at | TIMESTAMP | | |

**UQ:** (`campaign_id`, `contact_id`) — एक campaign में किसी को दो बार नहीं
**IDX:** (`campaign_id`, `status`)

---

### 12. `whatsapp_accounts` 🏢 (WABA)
Meta Embedded Signup से जुड़ा WhatsApp Business Account।

| Column | Type | Null | नोट |
|---|---|---|---|
| id | BIGINT UNSIGNED | NN | **PK** |
| tenant_id | BIGINT UNSIGNED | NN | **FK** → `tenants.id` `CASCADE` |
| waba_id | VARCHAR(64) | NN | **UQ (global)** — Meta की WABA ID; एक WABA एक ही tenant से जुड़ सकता है |
| meta_business_id | VARCHAR(64) | | Facebook Business Manager ID |
| name | VARCHAR(150) | | |
| currency | CHAR(3) | | Meta billing currency |
| access_token | TEXT | NN | 🔒 **encrypted** — कभी API response या log में नहीं |
| token_expires_at | TIMESTAMP | | |
| status | VARCHAR(20) | NN | `pending` · `active` · `disconnected` · `restricted` · `banned` |
| webhook_subscribed_at | TIMESTAMP | | |
| connected_by | BIGINT UNSIGNED | | **FK** → `users.id` `SET NULL` |
| created_at / updated_at / deleted_at | TIMESTAMP | | |

**Relationships:** has many → `whatsapp_numbers`

---

### 13. `whatsapp_numbers` 🏢
| Column | Type | Null | नोट |
|---|---|---|---|
| id | BIGINT UNSIGNED | NN | **PK** |
| tenant_id | BIGINT UNSIGNED | NN | **FK** → `tenants.id` `CASCADE` |
| whatsapp_account_id | BIGINT UNSIGNED | NN | **FK** → `whatsapp_accounts.id` `CASCADE` |
| phone_number_id | VARCHAR(64) | NN | **UQ (global)** — ⭐ webhook आने पर इसी से tenant पहचानते हैं |
| display_phone_number | VARCHAR(20) | NN | `+91 98765 43210` |
| verified_name | VARCHAR(150) | | Meta-approved business name |
| quality_rating | VARCHAR(10) | NN | `green` · `yellow` · `red` · `unknown` |
| messaging_limit_tier | VARCHAR(20) | | `TIER_1K`, `TIER_10K` … |
| status | VARCHAR(20) | NN | `pending` · `connected` · `flagged` · `restricted` · `disconnected` |
| is_default | BOOLEAN | NN | Tenant का मुख्य number |
| created_at / updated_at / deleted_at | TIMESTAMP | | |

**IDX:** (`tenant_id`, `status`)
**Relationships:** belongs to → `whatsapp_accounts`; has many → `conversations`, `messages`, `campaigns`

---

### 14. `conversations` 🏢
एक contact + एक WhatsApp number के बीच chat thread (Team Inbox में एक row)।

| Column | Type | Null | नोट |
|---|---|---|---|
| id | BIGINT UNSIGNED | NN | **PK** |
| ulid | CHAR(26) | NN | **UQ** |
| tenant_id | BIGINT UNSIGNED | NN | **FK** → `tenants.id` `CASCADE` |
| contact_id | BIGINT UNSIGNED | NN | **FK** → `contacts.id` `CASCADE` |
| whatsapp_number_id | BIGINT UNSIGNED | NN | **FK** → `whatsapp_numbers.id` `CASCADE` |
| assigned_agent_id | BIGINT UNSIGNED | | **FK** → `agents.id` `SET NULL` |
| team_id | BIGINT UNSIGNED | | **FK** → `teams.id` `SET NULL` |
| status | VARCHAR(20) | NN | `open` · `pending` · `resolved` · `closed` |
| last_message_at | TIMESTAMP | | Inbox sorting |
| last_message_preview | VARCHAR(255) | | Inbox list में दिखाने के लिए |
| last_inbound_at | TIMESTAMP | | ग्राहक का आख़िरी message |
| window_expires_at | TIMESTAMP | | ⭐ `last_inbound_at + 24h` — इसके बाद सिर्फ़ template message |
| unread_count | INT UNSIGNED | NN | default 0 |
| first_response_at | TIMESTAMP | | Response-time report |
| resolved_at | TIMESTAMP | | |
| created_at / updated_at | TIMESTAMP | | |

**IDX:** (`tenant_id`, `status`, `last_message_at`) — Inbox list; (`tenant_id`, `assigned_agent_id`, `status`) — "मेरी chats"; (`contact_id`, `whatsapp_number_id`)
**Relationships:** belongs to → `contacts`, `whatsapp_numbers`, `agents`, `teams`; has many → `messages`
**Rule:** एक contact + number का एक ही खुला (`open`/`pending`) conversation (application rule); resolved होने के बाद नया message → नया conversation।

---

### 15. `messages` 🏢 (सबसे बड़ी table)
| Column | Type | Null | नोट |
|---|---|---|---|
| id | BIGINT UNSIGNED | NN | **PK** |
| ulid | CHAR(26) | NN | **UQ** |
| tenant_id | BIGINT UNSIGNED | NN | **FK** → `tenants.id` `CASCADE` |
| conversation_id | BIGINT UNSIGNED | NN | **FK** → `conversations.id` `CASCADE` |
| contact_id | BIGINT UNSIGNED | NN | **FK** → `contacts.id` `CASCADE` |
| whatsapp_number_id | BIGINT UNSIGNED | NN | **FK** → `whatsapp_numbers.id` `CASCADE` |
| campaign_id | BIGINT UNSIGNED | | **FK** → `campaigns.id` `SET NULL` |
| direction | VARCHAR(10) | NN | `inbound` · `outbound` |
| type | VARCHAR(20) | NN | `text` · `image` · `video` · `audio` · `document` · `sticker` · `location` · `contacts` · `template` · `interactive` · `reaction` · `system` |
| body | TEXT | | Text / caption |
| payload | JSON | | Template components, buttons, location आदि |
| media_path | VARCHAR(255) | | हमारे storage में file |
| media_mime_type | VARCHAR(100) | | |
| wa_message_id | VARCHAR(128) | | **UQ** ⭐ Meta की message ID — duplicate webhooks पहचानने के लिए (idempotency) |
| reply_to_message_id | BIGINT UNSIGNED | | **FK** → `messages.id` `SET NULL` — quoted reply |
| status | VARCHAR(20) | NN | `queued` · `sent` · `delivered` · `read` · `failed` · `received` |
| error_code | VARCHAR(20) | | |
| error_message | VARCHAR(500) | | |
| sent_by_user_id | BIGINT UNSIGNED | | **FK** → `users.id` `SET NULL` — NULL = bot/campaign/inbound |
| pricing_category | VARCHAR(20) | | `marketing` · `utility` · `authentication` · `service` |
| cost | DECIMAL(12,4) | | Wallet कटौती |
| sent_at / delivered_at / read_at / failed_at | TIMESTAMP | | |
| created_at / updated_at | TIMESTAMP | | |

**IDX:** (`tenant_id`, `conversation_id`, `id`) — chat खोलने पर messages; (`tenant_id`, `created_at`) — reports
**आगे scale:** करोड़ों rows होने पर monthly partition / पुराने messages archive।

---

### 16. `teams` 🏢
| Column | Type | Null | नोट |
|---|---|---|---|
| id | BIGINT UNSIGNED | NN | **PK** |
| tenant_id | BIGINT UNSIGNED | NN | **FK** → `tenants.id` `CASCADE` |
| name | VARCHAR(100) | NN | "Sales", "Support" |
| description | VARCHAR(255) | | |
| assignment_strategy | VARCHAR(20) | NN | `manual` · `round_robin` · `least_busy` |
| is_active | BOOLEAN | NN | |
| created_at / updated_at / deleted_at | TIMESTAMP | | |

**UQ:** (`tenant_id`, `name`)
**Relationships:** belongs to many → `agents` (through `agent_team`); has many → `conversations`, `leads`

---

### 17. `agents` 🏢
Inbox में chat संभालने वाला व्यक्ति — एक tenant के अंदर user की "agent profile"।

| Column | Type | Null | नोट |
|---|---|---|---|
| id | BIGINT UNSIGNED | NN | **PK** |
| tenant_id | BIGINT UNSIGNED | NN | **FK** → `tenants.id` `CASCADE` |
| user_id | BIGINT UNSIGNED | NN | **FK** → `users.id` `CASCADE` |
| display_name | VARCHAR(100) | | ग्राहक को दिखने वाला नाम ("Priya from Support") |
| availability | VARCHAR(10) | NN | `online` · `away` · `offline` |
| max_concurrent_chats | SMALLINT UNSIGNED | NN | default 10 — auto-assign limit |
| last_seen_at | TIMESTAMP | | |
| is_active | BOOLEAN | NN | |
| created_at / updated_at | TIMESTAMP | | |

**UQ:** (`tenant_id`, `user_id`) — एक tenant में user की एक ही agent profile
**Relationships:** belongs to → `users`; belongs to many → `teams`; has many → `conversations` (assigned)

> **`tenant_users` vs `agents`:** `tenant_users` = "क्या यह user इस company में है और कौन-सा role?" (login/permission)। `agents` = "inbox में chats लेने की settings" (availability, limit)। Owner जो chat नहीं करता उसका agent row नहीं होगा।

### 17a. `agent_team` (pivot)
| Column | Type | नोट |
|---|---|---|
| agent_id | BIGINT UNSIGNED | **PK (part)**, **FK** → `agents.id` `CASCADE` |
| team_id | BIGINT UNSIGNED | **PK (part)**, **FK** → `teams.id` `CASCADE` |
| created_at | TIMESTAMP | |

---

### 18. `integrations` 🏢
| Column | Type | Null | नोट |
|---|---|---|---|
| id | BIGINT UNSIGNED | NN | **PK** |
| tenant_id | BIGINT UNSIGNED | NN | **FK** → `tenants.id` `CASCADE` |
| provider | VARCHAR(50) | NN | `shopify` · `woocommerce` · `google_sheets` · `zapier` · `razorpay` · `custom_webhook` |
| name | VARCHAR(100) | NN | "My Shopify Store" |
| status | VARCHAR(20) | NN | `active` · `error` · `disconnected` |
| credentials | TEXT | | 🔒 **encrypted** JSON (API keys, OAuth tokens) |
| settings | JSON | | Non-secret settings (store URL, sync options) |
| last_synced_at | TIMESTAMP | | |
| last_error | VARCHAR(500) | | |
| connected_by | BIGINT UNSIGNED | | **FK** → `users.id` `SET NULL` |
| created_at / updated_at / deleted_at | TIMESTAMP | | |

**IDX:** (`tenant_id`, `provider`)

---

### 19. `webhook_events` 🔀
बाहर से आए हर webhook की raw copy — debug, retry और duplicate रोकने के लिए।

| Column | Type | Null | नोट |
|---|---|---|---|
| id | BIGINT UNSIGNED | NN | **PK** |
| tenant_id | BIGINT UNSIGNED | ✅ NULL | **FK** → `tenants.id` `SET NULL` — पहले NULL; processing में tenant पहचानकर भरा जाता है |
| source | VARCHAR(20) | NN | `meta` · `razorpay` · `stripe` · `integration` |
| event_type | VARCHAR(50) | | `messages`, `statuses`, `template_status`, `payment.captured` |
| external_id | VARCHAR(191) | | Provider की event ID |
| whatsapp_number_id | BIGINT UNSIGNED | | **FK** → `whatsapp_numbers.id` `SET NULL` |
| payload | JSON | NN | पूरा raw body |
| signature_valid | BOOLEAN | NN | `X-Hub-Signature-256` जाँच का नतीजा |
| status | VARCHAR(20) | NN | `received` · `processing` · `processed` · `failed` · `ignored` |
| attempts | TINYINT UNSIGNED | NN | default 0 |
| error | TEXT | | |
| received_at | TIMESTAMP | NN | |
| processed_at | TIMESTAMP | | |

**UQ:** (`source`, `external_id`) — एक ही event दो बार process न हो
**IDX:** (`status`, `received_at`) — retry job; (`tenant_id`, `received_at`)
**Retention:** 30–90 दिन बाद पुराने processed events हटाने का scheduled job।

---

### 20. `audit_logs` 🔀 (append-only — कभी update/delete नहीं)
| Column | Type | Null | नोट |
|---|---|---|---|
| id | BIGINT UNSIGNED | NN | **PK** |
| tenant_id | BIGINT UNSIGNED | ✅ NULL | **FK** → `tenants.id` `CASCADE` — NULL = platform-level (super admin) action |
| user_id | BIGINT UNSIGNED | | **FK** → `users.id` `SET NULL` — किसने किया |
| impersonator_id | BIGINT UNSIGNED | | **FK** → `users.id` `SET NULL` — super admin "Login as" कर रहा था तो वह |
| event | VARCHAR(100) | NN | `contact.deleted`, `user.invited`, `whatsapp.connected`, `login.success` |
| auditable_type | VARCHAR(100) | | `App\Models\Contact` |
| auditable_id | BIGINT UNSIGNED | | |
| old_values | JSON | | बदलाव से पहले (secrets कभी नहीं) |
| new_values | JSON | | बदलाव के बाद |
| ip_address | VARCHAR(45) | | |
| user_agent | VARCHAR(512) | | |
| created_at | TIMESTAMP | NN | सिर्फ़ created_at (log बदलता नहीं) |

**IDX:** (`tenant_id`, `created_at`), (`auditable_type`, `auditable_id`), (`user_id`, `created_at`)

---

## 3. Relationships — सारांश

| Relationship | प्रकार |
|---|---|
| tenants → tenant_users ← users | Many-to-many (role के साथ) |
| roles ⟷ permissions (role_permission) | Many-to-many |
| tenant_users → roles | Many-to-one |
| tenants → subscriptions → subscription_plans | One-to-many / many-to-one |
| tenants → contacts → leads | One-to-many |
| lead_sources → leads | One-to-many |
| tenants → whatsapp_accounts → whatsapp_numbers | One-to-many |
| contacts + whatsapp_numbers → conversations → messages | One-to-many |
| agents ⟷ teams (agent_team) | Many-to-many |
| agents → conversations (assigned) | One-to-many |
| campaigns → campaign_recipients ← contacts | Many-to-many (status के साथ) |
| campaigns → messages | One-to-many |
| tenants → integrations, webhook_events, audit_logs | One-to-many |

---

## 4. Mermaid ER Diagram

> GitHub पर यह diagram अपने-आप चित्र बनकर दिखता है। VS Code में देखने के लिए "Markdown Preview Mermaid Support" extension चाहिए।
> जगह बचाने के लिए हर table के मुख्य columns दिखाए हैं; पूरे columns ऊपर section 2 में हैं।

```mermaid
erDiagram
    tenants ||--o{ tenant_users : "has members"
    users ||--o{ tenant_users : "belongs to"
    roles ||--o{ tenant_users : "assigned as"
    tenants |o--o{ roles : "custom roles"
    roles ||--o{ role_permission : grants
    permissions ||--o{ role_permission : "granted by"
    users |o--o{ tenants : "current workspace"

    subscription_plans ||--o{ subscriptions : "subscribed via"
    tenants ||--o{ subscriptions : has

    tenants ||--o{ contacts : owns
    contacts ||--o{ leads : generates
    lead_sources |o--o{ leads : "source of"
    tenants ||--o{ lead_sources : defines
    users |o--o{ leads : "assigned to"
    teams |o--o{ leads : "handled by"

    tenants ||--o{ whatsapp_accounts : connects
    whatsapp_accounts ||--o{ whatsapp_numbers : contains

    contacts ||--o{ conversations : "chats in"
    whatsapp_numbers ||--o{ conversations : "receives"
    agents |o--o{ conversations : "assigned"
    teams |o--o{ conversations : "routed to"
    conversations ||--o{ messages : contains
    contacts ||--o{ messages : "sends or receives"
    whatsapp_numbers ||--o{ messages : "via"

    tenants ||--o{ campaigns : runs
    whatsapp_numbers ||--o{ campaigns : "sent from"
    campaigns ||--o{ campaign_recipients : targets
    contacts ||--o{ campaign_recipients : "receives"
    campaigns |o--o{ messages : produces

    tenants ||--o{ teams : has
    tenants ||--o{ agents : has
    users ||--o{ agents : "acts as"
    agents ||--o{ agent_team : "member of"
    teams ||--o{ agent_team : includes

    tenants ||--o{ integrations : configures
    tenants |o--o{ webhook_events : receives
    whatsapp_numbers |o--o{ webhook_events : "about"
    tenants |o--o{ audit_logs : records
    users |o--o{ audit_logs : performs

    tenants {
        bigint id PK
        char ulid UK
        varchar name
        varchar slug UK
        varchar status
        varchar timezone
        json settings
    }
    users {
        bigint id PK
        char ulid UK
        varchar email UK
        varchar password
        boolean is_super_admin
        bigint current_tenant_id FK
        varchar status
    }
    roles {
        bigint id PK
        bigint tenant_id FK "NULL = system role"
        varchar slug
        boolean is_system
    }
    permissions {
        bigint id PK
        varchar name UK
        varchar group
    }
    role_permission {
        bigint role_id PK,FK
        bigint permission_id PK,FK
    }
    tenant_users {
        bigint id PK
        bigint tenant_id FK
        bigint user_id FK
        bigint role_id FK
        varchar status
    }
    subscription_plans {
        bigint id PK
        varchar slug UK
        decimal price_monthly
        int max_contacts
        json features
    }
    subscriptions {
        bigint id PK
        bigint tenant_id FK
        bigint subscription_plan_id FK
        varchar status
        timestamp current_period_end
    }
    contacts {
        bigint id PK
        char ulid UK
        bigint tenant_id FK
        varchar phone "UK with tenant_id"
        varchar opt_in_status
        json custom_attributes
    }
    lead_sources {
        bigint id PK
        bigint tenant_id FK
        varchar name
        varchar type
    }
    leads {
        bigint id PK
        bigint tenant_id FK
        bigint contact_id FK
        bigint lead_source_id FK
        bigint assigned_user_id FK
        bigint team_id FK
        varchar status
        decimal value
    }
    whatsapp_accounts {
        bigint id PK
        bigint tenant_id FK
        varchar waba_id UK
        text access_token "encrypted"
        varchar status
    }
    whatsapp_numbers {
        bigint id PK
        bigint tenant_id FK
        bigint whatsapp_account_id FK
        varchar phone_number_id UK
        varchar display_phone_number
        varchar quality_rating
    }
    conversations {
        bigint id PK
        bigint tenant_id FK
        bigint contact_id FK
        bigint whatsapp_number_id FK
        bigint assigned_agent_id FK
        bigint team_id FK
        varchar status
        timestamp window_expires_at
    }
    messages {
        bigint id PK
        bigint tenant_id FK
        bigint conversation_id FK
        bigint contact_id FK
        bigint whatsapp_number_id FK
        bigint campaign_id FK
        varchar direction
        varchar type
        varchar wa_message_id UK
        varchar status
    }
    campaigns {
        bigint id PK
        bigint tenant_id FK
        bigint whatsapp_number_id FK
        varchar template_name
        varchar status
        timestamp scheduled_at
    }
    campaign_recipients {
        bigint id PK
        bigint tenant_id FK
        bigint campaign_id FK
        bigint contact_id FK
        bigint message_id FK
        varchar status
    }
    teams {
        bigint id PK
        bigint tenant_id FK
        varchar name
        varchar assignment_strategy
    }
    agents {
        bigint id PK
        bigint tenant_id FK
        bigint user_id FK
        varchar availability
        smallint max_concurrent_chats
    }
    agent_team {
        bigint agent_id PK,FK
        bigint team_id PK,FK
    }
    integrations {
        bigint id PK
        bigint tenant_id FK
        varchar provider
        text credentials "encrypted"
        varchar status
    }
    webhook_events {
        bigint id PK
        bigint tenant_id FK "nullable"
        varchar source
        varchar external_id
        json payload
        varchar status
    }
    audit_logs {
        bigint id PK
        bigint tenant_id FK "nullable"
        bigint user_id FK
        bigint impersonator_id FK
        varchar event
        json old_values
        json new_values
    }
```

---

## 5. Migrations का क्रम (approval के बाद)

FK की वजह से tables इसी क्रम में बनेंगी:

1. `tenants` → `users` में नए columns
2. `permissions` → `roles` → `role_permission` → `tenant_users`
3. `subscription_plans` → `subscriptions`
4. `teams` → `agents` → `agent_team`
5. `whatsapp_accounts` → `whatsapp_numbers`
6. `contacts` → `lead_sources` → `leads`
7. `conversations` → `campaigns` → `messages` → `campaign_recipients`
8. `integrations` → `webhook_events` → `audit_logs`

साथ में: Models (`BelongsToTenant` trait), PHP Enums (status values), Seeders (system roles, permissions, plans, default lead sources), और tenant isolation tests।

---

## 6. बाद के steps में जुड़ने वाली tables (अभी नहीं)

`tags`, `contact_tag`, `custom_fields`, `segments`, `notes`, `message_templates`, `quick_replies`, `chatbot_flows`, `auto_replies`, `wallets`, `wallet_transactions`, `invoices`, `payments`, `api_keys`, `outgoing_webhooks`, `media_files`
