# WhatsApp Business Platform — Module Architecture (Step 22, design only)

> Status: **Phase A ✅ बना** (migration, models, provider layer, Meta Cloud provider, tests) — Phase B–E बाकी।
> Base: Meta **WhatsApp Cloud API** (Graph API, `config('services.meta.graph_version')`) — On-Premises API बंद हो चुकी है, इसलिए सिर्फ़ Cloud API।

---

## 1. आज क्या पहले से है (audit)

| Table / code | हालत | इस design में |
|---|---|---|
| `whatsapp_accounts` (WABA, encrypted `access_token`, `waba_id` globally unique) | ✅ बना है | **रखेंगे** + कुछ columns जोड़ेंगे |
| `whatsapp_numbers` (`phone_number_id` globally unique, quality, tier, `is_default`) | ✅ | **रखेंगे** + columns |
| `contacts` (E.164 `phone`, `wa_id`, opt-in, unique `tenant_id+phone`) | ✅ | रखेंगे + `bsuid` |
| `conversations` (contact × number, 24h `window_expires_at`, assignment) | ✅ | रखेंगे |
| `messages` (`wa_message_id` unique, status timestamps, pricing, media) | ✅ | रखेंगे + columns |
| `campaigns`, `campaign_recipients` | ✅ | बाद के step में templates से जोड़ेंगे |
| `webhook_events` (raw payload, dedupe `source+external_id`, retry status) | ✅ | रखेंगे (WhatsApp भी यहीं) |
| `integrations` (encrypted credentials) | ✅ | BSP credentials के लिए नहीं — provider config account पर ही |
| WhatsApp **webhook endpoint** | ❌ (`MetaWebhookController` सिर्फ़ `object=page` लेता है) | नया |
| **Embedded Signup** (tenant खुद connect करे) | ❌ (accounts अभी सिर्फ़ read-only API) | नया |
| **Message templates** table | ❌ | नया `whatsapp_templates` |
| **Status history** | ❌ (सिर्फ़ latest status) | नया `message_status_events` |
| **Provider interface** (BSP) | ❌ | नया `WhatsAppProvider` contract |

👉 **Database architecture बदलने का कारण:** मौजूदा tables सही दिशा में हैं, इसलिए कोई table drop / rename नहीं। सिर्फ़ *additive* बदलाव — 2 नई tables + कुछ nullable columns — ताकि (a) tenant खुद onboarding कर सके, (b) Meta के status / template / quality webhooks सुरक्षित रहें, (c) भविष्य में BSP जोड़ते समय schema न बदलना पड़े।

---

## 2. Layered architecture

```
┌───────────────────────────── Frontend (React) ─────────────────────────────┐
│ Integrations → "Connect WhatsApp" (Embedded Signup popup)  · Inbox · Templates │
└───────────────┬──────────────────────────────────────────────▲─────────────┘
                │ /api/v1/* (Sanctum, tenant middleware)       │ polling / (later) websockets
┌───────────────▼──────────────────────────────────────────────┴─────────────┐
│ HTTP Controllers (thin)                                                     │
│  WhatsappOnboardingController · WhatsappAccountController · TemplateController│
│  ConversationController / MessageController · Webhooks\WhatsAppWebhookController│
├─────────────────────────────────────────────────────────────────────────────┤
│ Domain services (provider-agnostic)                                         │
│  OnboardingService · MessageSender · InboundMessageHandler · StatusUpdater   │
│  TemplateSyncService · AccountHealthService · MediaService · WindowPolicy    │
├─────────────────────────────────────────────────────────────────────────────┤
│ Provider layer      interface WhatsAppProvider                               │
│   ├── MetaCloudProvider   (अभी — Graph API, Embedded Signup)                │
│   └── (future) Dialog360Provider / GupshupProvider / TwilioProvider …        │
│  ProviderRegistry: account->provider → implementation                        │
├─────────────────────────────────────────────────────────────────────────────┤
│ Infrastructure: Http client (retry, timeouts) · Redis queues · Cache (rate  │
│ limits, throttle) · Private storage (media) · Encrypted DB columns · Logs   │
└─────────────────────────────────────────────────────────────────────────────┘
```

### Queues (Redis)
| Queue | Jobs | क्यों अलग |
|---|---|---|
| `webhooks` | `ProcessWhatsAppWebhook` | Meta को तुरंत 200; processing बाद में, retry के साथ |
| `messages` | `SendWhatsAppMessage` | agent replies — low latency |
| `campaigns` | `SendCampaignBatch` | bulk; per-number throughput limiter |
| `media` | `DownloadInboundMedia` | Meta media URL ~5 मिनट valid; तुरंत download |
| `default` | template sync, health checks | scheduled |

---

## 3. Provider interface (BSP-ready)

Domain code कभी Graph API URL नहीं जानता — सिर्फ़ यह contract:

```php
interface WhatsAppProvider
{
    // Onboarding / account
    public function completeSignup(OnboardingPayload $p): ConnectedAccount;   // code → token, WABA, numbers
    public function syncAccount(WhatsappAccount $a): AccountSnapshot;         // name, review status, limits
    public function syncNumbers(WhatsappAccount $a): array;                   // NumberSnapshot[]
    public function registerNumber(WhatsappNumber $n, string $pin): void;     // Cloud API register
    public function subscribeWebhooks(WhatsappAccount $a): void;
    public function disconnect(WhatsappAccount $a): void;                     // unsubscribe / revoke

    // Messaging
    public function send(WhatsappNumber $from, OutboundMessage $m): SendResult;   // → provider message id
    public function markRead(WhatsappNumber $n, string $providerMessageId): void;
    public function uploadMedia(WhatsappNumber $n, MediaFile $f): string;          // → media id
    public function downloadMedia(WhatsappNumber $n, string $mediaId): MediaFile;

    // Templates
    public function listTemplates(WhatsappAccount $a): array;
    public function createTemplate(WhatsappAccount $a, TemplateDraft $t): string;
    public function deleteTemplate(WhatsappAccount $a, string $name): void;

    // Webhooks
    public function verifyWebhook(Request $r): bool;                 // signature
    public function parseWebhook(array $payload): array;             // → NormalizedEvent[]
}
```

- **Normalized DTOs**: `InboundMessage`, `StatusUpdate`, `TemplateStatusChanged`, `NumberQualityChanged`, `AccountUpdated`, `ProviderError` (code, title, retryable, kind=auth|rate|policy|recipient|transient)।
- `whatsapp_accounts.provider` (`meta_cloud` default) → `ProviderRegistry` सही implementation देता है।
- हर BSP का अपना webhook route (`/api/webhooks/whatsapp/{provider}`) पर वही `InboundMessageHandler` / `StatusUpdater`।
- Tests: `FakeWhatsAppProvider` से domain logic बिना HTTP के test।

---

## 4. Database — ER diagram

```mermaid
erDiagram
    TENANTS ||--o{ WHATSAPP_ACCOUNTS : owns
    TENANTS ||--o{ CONTACTS : owns
    WHATSAPP_ACCOUNTS ||--o{ WHATSAPP_NUMBERS : has
    WHATSAPP_ACCOUNTS ||--o{ WHATSAPP_TEMPLATES : has
    WHATSAPP_NUMBERS ||--o{ CONVERSATIONS : "talks on"
    CONTACTS ||--o{ CONVERSATIONS : "talks in"
    CONVERSATIONS ||--o{ MESSAGES : contains
    WHATSAPP_TEMPLATES ||--o{ MESSAGES : "used by"
    MESSAGES ||--o{ MESSAGE_STATUS_EVENTS : "status history"
    WHATSAPP_NUMBERS ||--o{ WEBHOOK_EVENTS : "routed to"
    MESSAGES ||--o| MESSAGES : "reply_to"
    CAMPAIGNS ||--o{ MESSAGES : sends
    WHATSAPP_NUMBERS ||--o{ CAMPAIGNS : "sends from"

    WHATSAPP_ACCOUNTS {
        bigint id PK
        bigint tenant_id FK
        string provider "meta_cloud (new)"
        string waba_id UK "global unique"
        string meta_business_id
        string name
        text access_token "encrypted, hidden"
        string token_type "system_user|business_integration (new)"
        timestamp token_expires_at
        json granted_scopes "(new)"
        string status "pending|active|restricted|disconnected|error"
        string account_review_status "(new)"
        string business_verification_status "(new)"
        timestamp webhook_subscribed_at
        timestamp last_synced_at "(new)"
        string last_error "(new)"
        timestamp reconnect_notified_at "(new)"
    }
    WHATSAPP_NUMBERS {
        bigint id PK
        bigint tenant_id FK
        bigint whatsapp_account_id FK
        string phone_number_id UK "global unique, webhook routing"
        string display_phone_number
        string verified_name
        string name_status "(new)"
        string quality_rating "GREEN|YELLOW|RED"
        string messaging_limit_tier
        string throughput_level "(new)"
        string code_verification_status "(new)"
        text two_step_pin "encrypted (new)"
        timestamp registered_at "(new)"
        string status
        bool is_default
    }
    CONTACTS {
        bigint id PK
        bigint tenant_id FK
        string phone "E164, unique per tenant"
        string wa_id
        string bsuid "(new, future usernames)"
        string opt_in_status
        timestamp opted_in_at
        timestamp opted_out_at
    }
    CONVERSATIONS {
        bigint id PK
        bigint tenant_id FK
        bigint contact_id FK
        bigint whatsapp_number_id FK
        string status
        timestamp last_inbound_at
        timestamp window_expires_at "24h service window"
        int unread_count
    }
    MESSAGES {
        bigint id PK
        bigint tenant_id FK
        bigint conversation_id FK
        bigint whatsapp_number_id FK
        bigint template_id FK "(new, nullable)"
        string direction "in|out"
        string type
        text body
        json payload
        string wa_message_id UK "idempotency"
        string media_id "(new) provider media id"
        string media_path "private storage"
        string status "queued|sent|delivered|read|failed"
        string error_code
        string pricing_category
        bool billable "(new)"
        timestamp sent_at
        timestamp delivered_at
        timestamp read_at
    }
    MESSAGE_STATUS_EVENTS {
        bigint id PK
        bigint tenant_id FK
        bigint message_id FK
        string wa_message_id
        string status
        string error_code
        string error_title
        json pricing
        timestamp occurred_at "Meta timestamp"
        timestamp received_at
    }
    WHATSAPP_TEMPLATES {
        bigint id PK
        bigint tenant_id FK
        bigint whatsapp_account_id FK
        string meta_template_id
        string name
        string language
        string category "MARKETING|UTILITY|AUTHENTICATION"
        string status "APPROVED|PENDING|REJECTED|PAUSED|DISABLED"
        string quality_score
        json components
        string rejected_reason
        timestamp last_synced_at
    }
    WEBHOOK_EVENTS {
        bigint id PK
        bigint tenant_id FK "nullable until routed"
        string source "whatsapp"
        string event_type "messages|statuses|template|quality|account"
        string external_id UK "dedupe"
        bigint whatsapp_number_id FK
        json payload
        bool signature_valid
        string status "received|processed|failed|ignored"
        int attempts
    }
```

### नई / बदली tables — कारण

| बदलाव | कारण |
|---|---|
| **`message_status_events`** (नई) | Meta एक message के `sent → delivered → read` / `failed` अलग-अलग webhooks भेजता है, कभी **गलत क्रम** में। History रखने से debugging, billing (`pricing.billable`, `category`) और reports सही; `messages.status` सिर्फ़ *आगे* बढ़ता है (rank: queued < sent < delivered < read; failed अलग)। Unique `(wa_message_id, status)` → duplicate webhook बेअसर। |
| **`whatsapp_templates`** (नई) | Business-initiated messages (24h window के बाहर) सिर्फ़ **approved templates** से। Template status / category / quality webhooks आते हैं — local copy से campaign builder बिना हर बार Graph API call के। Unique `(whatsapp_account_id, name, language)`। |
| `whatsapp_accounts.provider` | BSP interface — schema बदले बिना नया provider। |
| `token_type`, `granted_scopes`, review / verification status, `last_error`, `reconnect_notified_at` | Embedded Signup token प्रकार, permission जाँच, "Needs reconnect" UX (Facebook / Instagram / YouTube जैसा pattern)। |
| `whatsapp_numbers.two_step_pin` (encrypted), `registered_at`, `name_status`, `throughput_level`, `code_verification_status` | Cloud API पर number **register** करने के लिए 6-digit PIN ज़रूरी; display name approval और throughput UI में दिखाना। |
| `contacts.bsuid` | Meta WhatsApp **usernames / business-scoped user IDs** ला रहा है — कुछ webhooks में phone की जगह user id आ सकता है। अभी nullable; contact matching पहले `wa_id`/phone, फिर `bsuid`। |
| `messages.template_id`, `media_id`, `billable` | Template analytics, media re-download, cost reports। |

### Index / constraint नीति
- हर table पर `tenant_id` + पहला index `tenant_id` से शुरू (list queries)।
- Global unique सिर्फ़ Meta के global IDs पर: `waba_id`, `phone_number_id`, `wa_message_id` — एक WABA / number दो tenants से connect **नहीं** हो सकता।
- `webhook_events (source, external_id)` unique → Meta retries से duplicate processing नहीं।
- Raw `webhook_events.payload` में PII है → **30 दिन** बाद purge (scheduled), processed rows का payload null।

---

## 5. Tenant isolation

1. सभी models `BelongsToTenant` → `TenantScope` (tenant नहीं = कोई row नहीं, fail-closed)।
2. API: tenant सिर्फ़ **session membership** से (`tenant` middleware) — frontend का `tenant_id` कभी नहीं माना जाता।
3. Webhook (कोई login नहीं): signature verify → `phone_number_id` (या `waba_id`) से `whatsapp_numbers` → उसका `tenant_id` → `CurrentTenant::runAs()` में processing। Unknown number → `ignored`।
4. Cross-tenant writes: `BelongsToTenant::creating` पहले से `TenantViolation` फेंकता है; services conversation / contact / number को उसी tenant के query से लाते हैं।
5. Route-model binding → दूसरे tenant का record **404**।
6. Permissions: `integrations.manage` (connect / disconnect / numbers), `templates.manage`, `inbox.*` (पहले से), `campaigns.*`।
7. Tokens per-tenant: हर WABA का अपना token; एक tenant का token दूसरे के लिए कभी use नहीं।

---

## 6. Flows

### 6.1 Onboarding — Embedded Signup (tenant खुद connect)
```
Tenant admin → "Connect WhatsApp" → FB JS SDK FB.login({config_id, response_type:'code',
   override_default_response_type:true, extras:{sessionInfoVersion:3, featureType:'...'}})
   ├─ popup में: Meta Business portfolio चुनना/बनाना → WABA → phone number + OTP → display name
   ├─ window.postMessage (WA_EMBEDDED_SIGNUP): { waba_id, phone_number_id }   ← frontend पकड़ता है
   └─ callback: code (≈30 सेकंड valid)
Frontend → POST /api/v1/whatsapp/onboarding {code, waba_id, phone_number_id, state}
Backend (MetaCloudProvider):
   1. code → business integration system user token (GET /oauth/access_token)   [encrypt]
   2. debug_token → granted scopes + WABA ids की जाँच (postMessage वाले ids पर अंधा भरोसा नहीं)
   3. GET /{waba_id} , /{waba_id}/phone_numbers  → accounts + numbers save
   4. POST /{waba_id}/subscribed_apps            → इस WABA के webhooks हमारे app पर
   5. POST /{phone_number_id}/register {messaging_product:'whatsapp', pin}  → Cloud API पर चालू
   6. Audit log; status=active
```
- Billing: tenant अपने Business Manager में **अपना payment method** जोड़ता है (Meta सीधे उसी से charge करता है)। Solution Partner credit line बाद का विकल्प।
- Multiple numbers: एक WABA में कई numbers / एक tenant के कई WABA — दोनों supported (`whatsapp_numbers.is_default` से default sender)।

### 6.2 Inbound message
```
Meta → POST /api/webhooks/whatsapp  (X-Hub-Signature-256 = HMAC-SHA256(raw body, APP_SECRET))
  → signature fail: 401, कुछ save नहीं
  → webhook_events में insertOrIgnore (dedupe) → 200 OK तुरंत
  → queue ProcessWhatsAppWebhook:
       number → tenant → runAs
       contact firstOrCreate (wa_id / phone, profile.name)
       conversation (contact × number) → last_inbound_at, window_expires_at = +24h
       message insert (wa_message_id unique) ; media → DownloadInboundMedia
       automations / assignment / lead linking (पहले के steps)
```

### 6.3 Outbound message
```
Agent / campaign → MessageSender
  → WindowPolicy: 24h window खुला? नहीं → सिर्फ़ APPROVED template
  → opt-out contact? → block
  → message row (status=queued) → queue SendWhatsAppMessage
       per-number throughput limiter (Redis) → provider->send()
       → wa_message_id save, status=sent  |  error → classify:
            auth (190) → account "Needs reconnect"
            rate (130429, 131056 pair-rate) → backoff retry
            policy (131047 window closed, 131026 undeliverable, 132xxx template) → failed, retry नहीं
```

### 6.4 Status webhooks
`statuses[]` → `message_status_events` insert (dedupe) → `messages` status forward-only update + timestamps + `pricing` → campaign counters।

### 6.5 दूसरे webhook fields (subscribe)
`messages` (messages + statuses + errors) · `message_template_status_update` · `message_template_quality_update` · `template_category_update` · `phone_number_quality_update` · `phone_number_name_update` · `account_update` (ban / restriction / disconnect) · `account_review_update` · `business_capability_update` (limits) · `security`।

---

## 7. Token & secret security

| Secret | कहाँ | सुरक्षा |
|---|---|---|
| WABA access token (system user / business integration) | `whatsapp_accounts.access_token` | Laravel `encrypted` cast (APP_KEY, AES-256), `#[Hidden]`, logs / audit / API में कभी नहीं; Graph calls में `Authorization: Bearer` header + `appsecret_proof` |
| 2-step verification PIN | `whatsapp_numbers.two_step_pin` | encrypted, hidden |
| `META_APP_SECRET`, `META_WEBHOOK_VERIFY_TOKEN`, `WHATSAPP_EMBEDDED_SIGNUP_CONFIG_ID` | `.env` | git में नहीं; `.env.example` में खाली |
| Inbound media | `storage/app/private/whatsapp/{tenant}/…` | public URL नहीं; signed, permission-checked download route |

- APP_KEY rotation: `APP_PREVIOUS_KEYS` से पुराने tokens पढ़े जा सकते हैं।
- Disconnect: `DELETE /{waba_id}/subscribed_apps` + token DB से मिटाओ (soft delete row पर token null)।
- Daily `whatsapp:check-accounts`: token valid? (`debug_token`), quality / limit sync; invalid → "Needs reconnect" + एक email।

---

## 8. Meta limits (design में ध्यान)

| Limit | असर |
|---|---|
| **24-घंटे customer service window** | Window के बाहर सिर्फ़ template; free-form reply बंद (UI में timer) |
| **Templates** approval + quality / pause | Campaign से पहले status check; PAUSED / DISABLED पर रोक |
| **Messaging limits** (business-initiated, unique users / 24h — tiers; Meta अब इन्हें business portfolio स्तर पर साझा गिनता है) | Campaign size सीमा; tier UI में |
| **Throughput** ~80 msg/s per number (default; ज़्यादा eligible numbers पर) | Redis limiter; error 130429 पर backoff |
| **Pair rate limit** (एक ही user को बहुत जल्दी-जल्दी) | 131056 → delay |
| **Quality rating** GREEN/YELLOW/RED | RED / flagged → campaigns रोकने की चेतावनी |
| **Pricing** — per-message (marketing / utility / authentication templates; service replies free) | `pricing` webhook से cost; estimate campaign से पहले |
| Media URL ~5 मिनट valid; media size / type limits | Inbound media तुरंत download; outbound validation |
| Webhooks: Meta retry करता है अगर 200 न मिले | तेज़ 200 + dedupe ज़रूरी |
| Graph API version deprecation (~2 साल) | `META_GRAPH_VERSION` config, एक जगह |

(सटीक numbers Meta समय-समय पर बदलता है — implementation के समय developers.facebook.com/docs/whatsapp की current values देखी जाएँगी, code में hard-coded नहीं, config में।)

---

## 9. Integration requirements (platform owner checklist)

1. **Meta Business portfolio** — *Business verification* पूरा।
2. **Meta App** (type: Business) + products: **WhatsApp**, **Facebook Login for Business**, Webhooks।
3. **Tech Provider** बनना (दूसरे businesses को Embedded Signup से onboard करने के लिए) — बाद में चाहें तो Solution Partner।
4. **App Review / Advanced access**: `whatsapp_business_management`, `whatsapp_business_messaging` (और ज़रूरत पर `business_management`) — screencast के साथ।
5. **Embedded Signup configuration** (Facebook Login for Business → configuration) → `config_id`।
6. **Webhook**: public HTTPS URL (valid TLS) `https://<domain>/api/webhooks/whatsapp`, verify token; app स्तर पर `whatsapp_business_account` object के fields subscribe। Local dev के लिए tunnel (ngrok / cloudflared)।
7. App में Privacy Policy, Terms, **Data deletion** URL (Step 19 का endpoint reuse)।
8. Tenant की तरफ़: अपना Meta Business portfolio, एक phone number जो किसी और WhatsApp app पर active न हो (या migrate), display name guidelines, payment method, **opt-in** लेकर ही messages (WhatsApp Business Messaging Policy + Commerce Policy)।
9. `.env`: `META_APP_ID`, `META_APP_SECRET`, `META_GRAPH_VERSION`, `META_WEBHOOK_VERIFY_TOKEN` (पहले से) + नया `WHATSAPP_EMBEDDED_SIGNUP_CONFIG_ID`।

---

## 10. Implementation phases (प्रस्ताव)

| Step | काम |
|---|---|
| A | Migrations (additive) + models + `WhatsAppProvider` contract + `MetaCloudProvider` (Graph client, error classification) + Fake provider |
| B | Embedded Signup onboarding + accounts / numbers UI (connect, register, default number, disconnect, health) |
| C | Webhook endpoint + inbound / status processing + media |
| D | Outbound send (inbox reply, window policy, throughput, retries) |
| E | Templates sync / create + campaigns को templates से जोड़ना |
| हर step | Pest tests (Http::fake / Fake provider), tenant isolation tests, docs |

---

## 11. Phase A — क्या बना (code map)

| Area | Files |
|---|---|
| Migration (additive, up/down दोनों test) | `database/migrations/2026_12_16_100001_extend_whatsapp_module_tables.php` |
| नए models | `WhatsappTemplate`, `MessageStatusEvent` (दोनों `BelongsToTenant`) |
| बदले models | `WhatsappAccount` (provider, scopes, review…), `WhatsappNumber` (encrypted hidden `two_step_pin`…), `Message` (template, media id, billable), `Contact` (`bsuid`), `MessageStatus::canAdvanceTo()` |
| Config | `config/whatsapp.php` (providers map, required scopes, webhook fields, Graph fields) + `.env` `WHATSAPP_EMBEDDED_SIGNUP_CONFIG_ID` |
| Contract | `app/Services/WhatsApp/Contracts/WhatsAppProvider.php` |
| DTOs | `app/Services/WhatsApp/Data/*` (OnboardingPayload, ConnectedAccount, AccountSnapshot, NumberSnapshot, OutboundMessage, SendResult, MediaFile, TemplateDraft, TemplateSnapshot) |
| Normalized webhook events | `app/Services/WhatsApp/Events/*` (InboundMessage, StatusUpdate, TemplateStatusChanged, NumberUpdated, AccountUpdated) — हर event का `dedupeKey()` |
| Errors | `WhatsAppProviderException` (kind: auth / rate / transient / policy / recipient / invalid / config; `isRetryable()`, `needsReconnect()`) |
| Registry | `ProviderRegistry` — `for($account|$number)` → provider (scoped binding) |
| Meta | `Meta/CloudApiClient` (Bearer + `appsecret_proof`, JSON / multipart / media download), `Meta/MetaErrorClassifier`, `Meta/MetaWebhookParser`, `Meta/MetaCloudProvider` |
| Tests | `tests/Feature/WhatsApp/WhatsAppProviderTest.php` (20) + `tests/Support/FakeWhatsAppProvider.php` |

**Migration सीख:** MySQL foreign key के लिए बना automatic `tenant_id` index, नया composite index `(tenant_id, …)` बनते ही चुपचाप हटा देता है — फिर `down()` में वह composite index drop नहीं होता। इसलिए `whatsapp_accounts (tenant_id, provider)` index नहीं रखा (provider-wise query दुर्लभ है)।