# WebWhatsApp SaaS — Software Architecture (WATI / AiSensy जैसा)

> Stack: Laravel 13 · PHP 8.3+ · React · TypeScript · Tailwind CSS · MySQL · Redis
> Status: Step 1 — Architecture (अभी कोई application code नहीं)

---

## 0. पूरा सिस्टम एक नज़र में

```
                 ┌──────────────────────────────────────────────┐
   Browser  ───► │  React + TypeScript + Tailwind (Inertia.js)   │
 (Tenant/Agent/  └───────────────┬──────────────────────────────┘
  Super Admin)                   │ HTTP (pages, forms)  + WebSocket (live chat)
                                 ▼
                 ┌──────────────────────────────────────────────┐
                 │              Laravel 13 Application           │
                 │  Routes → Middleware → Controllers → Services │
                 │  Models (tenant scoped) · Policies · Events   │
                 └──────┬──────────────┬──────────────┬─────────┘
                        │              │              │
                        ▼              ▼              ▼
                    MySQL          Redis          Laravel Reverb
                 (सारा data)   (Queue, Cache,    (Realtime WebSocket)
                               Session, Locks)
                        ▲              │
                        │              ▼
                        │      Queue Workers (Horizon)
                        │      - Message भेजना
                        │      - Campaign/Broadcast
                        │      - Webhook process करना
                        │              │
                        │              ▼
                        │   ┌─────────────────────────┐
                        └───│  Meta WhatsApp Cloud API │
           Webhook (incoming│  (graph.facebook.com)    │
           messages/status) └─────────────────────────┘
```

**आसान भाषा में:** user browser में React app खोलता है → Laravel request संभालता है → data MySQL में सेव होता है → भारी काम (जैसे 10,000 लोगों को message भेजना) Redis queue में डाल दिया जाता है ताकि background workers उसे धीरे-धीरे करें → WhatsApp से आने वाले messages webhook के ज़रिए Laravel तक आते हैं → Reverb उन्हें तुरंत screen पर दिखा देता है।

---

## 1. Backend Architecture (Laravel 13)

### Pattern: "Modular Monolith"
एक ही Laravel project, लेकिन code को **modules** (features) में बाँटा जाएगा। Beginner के लिए microservices बहुत मुश्किल हैं; monolith आसान है और बाद में scale भी होता है।

### Request का सफ़र (Layers)
```
Route → Middleware (login? कौन-सा tenant?) → FormRequest (validation)
      → Controller (सिर्फ़ request लेना/response देना)
      → Service class (असली business logic)
      → Model (Eloquent, database)
      → Event / Job (background काम)
```
**Rule:** Controller पतला रहेगा, logic Service में होगा। इससे code साफ़ रहता है और test करना आसान होता है।

### Modules
| Module | काम |
|---|---|
| Auth | Login, Register, 2FA, Password reset |
| Tenant (Workspace) | Company/workspace बनाना, team members invite करना |
| WhatsApp | Number जोड़ना, message भेजना/पाना, webhook |
| Inbox | Team inbox, live chat, assign करना |
| Contacts (CRM) | Contacts, tags, segments, custom fields, CSV import |
| Templates | WhatsApp message templates बनाना, Meta से approve कराना |
| Campaigns | Broadcast / bulk message, schedule करना |
| Chatbot / Automation | Keyword reply, welcome message, flow builder |
| Billing | Plans, subscription, wallet (message credit), invoices |
| Developer API | Tenants के लिए API keys + outgoing webhooks |
| Admin | Super admin panel |

### Folder Structure (प्रस्तावित)
```
app/
  Http/Controllers/{Tenant,Admin,Webhook,Api}/
  Http/Requests/          ← validation
  Http/Middleware/        ← tenant resolve, role check
  Models/
  Services/               ← business logic (WhatsAppService, CampaignService…)
  Jobs/                   ← background काम (SendMessageJob, ProcessWebhookJob…)
  Events/  Listeners/
  Policies/               ← permission rules
  Support/Tenancy/        ← multi-tenant helper (BelongsToTenant trait)
```

### ज़रूरी Laravel tools
- **Laravel React Starter Kit** — Inertia + React + TypeScript + Tailwind पहले से सेट
- **Laravel Horizon** — Redis queues को चलाना और dashboard पर देखना
- **Laravel Reverb** — अपना WebSocket server (live chat के लिए)
- **Laravel Sanctum** — Developer API tokens
- **Laravel Scheduler** — scheduled campaigns, cleanup काम
- **spatie/laravel-permission** — roles & permissions (teams mode के साथ)

---

## 2. Frontend Architecture (React + TypeScript + Tailwind)

### तरीका: अलग `backend/` (Laravel API) + अलग `frontend/` (React SPA)
> Step 3 में तय हुआ: project दो folders में बँटा है।
> - `backend/` — Laravel 13, सिर्फ़ JSON API (`/api/v1/...`)
> - `frontend/` — React + TypeScript + Vite + Tailwind (अलग dev server, `http://localhost:5173`)
>
> Login के लिए **Laravel Sanctum** (SPA cookie auth + API tokens)। भविष्य में mobile app भी इसी API से चल सकेगा।

### Folder Structure
```
frontend/src/
  pages/                ← हर screen एक page (Inbox, Contacts, Campaigns…)
    tenant/  admin/  auth/
  layouts/              ← TenantLayout (sidebar), AdminLayout, AuthLayout
  components/
    ui/                 ← Button, Input, Modal, Table (shadcn/ui)
    inbox/  contacts/  campaigns/  chatbot/
  hooks/                ← useChat, useEcho (realtime), usePermission
  types/                ← TypeScript types (Contact, Message, Campaign…)
  lib/                  ← helpers (date format, phone format)
```

### मुख्य Screens
- **Tenant:** Dashboard, Team Inbox (WhatsApp Web जैसा), Contacts, Templates, Campaigns, Chatbot Builder, Analytics, Settings (WhatsApp number, team, billing, API keys)
- **Admin:** Tenants, Plans, Payments, Usage, System health

### Realtime
**Laravel Echo + Reverb** — नया message आते ही inbox बिना refresh के update होगा।

---

## 3. Database Architecture (MySQL)

**Rule:** लगभग हर tenant वाली table में `tenant_id` column होगा (index के साथ)।

### Platform / Account Tables
| Table | क्या रखेगी |
|---|---|
| `users` | सभी लोग (super admin, tenant owner, agents) |
| `tenants` | हर company/workspace (name, slug, status, plan) |
| `tenant_user` | कौन user किस tenant में है + role |
| `plans` | Starter / Pro / Enterprise की limits और कीमत |
| `subscriptions` | किस tenant का कौन-सा plan, कब तक |
| `wallets`, `wallet_transactions` | Message credit balance और लेन-देन |
| `invoices`, `payments` | Billing records (Razorpay/Stripe) |

### WhatsApp Tables
| Table | क्या रखेगी |
|---|---|
| `whatsapp_accounts` | WABA ID, phone_number_id, display number, **encrypted access token**, quality rating |
| `message_templates` | Template name, language, category, body, status (approved/rejected) |
| `conversations` | एक contact के साथ chat thread (status, assigned agent, last message, 24-घंटे window कब ख़त्म) |
| `messages` | हर message (direction in/out, type text/image/template, wa_message_id, status sent/delivered/read/failed) |
| `media_files` | Images/videos/documents का path |
| `webhook_events` | Meta से आया raw webhook (debug और retry के लिए) |

### CRM Tables
| Table | क्या रखेगी |
|---|---|
| `contacts` | नाम, phone (unique per tenant), opt-in status, source |
| `tags`, `contact_tag` | Tags (VIP, Lead, Customer…) |
| `custom_fields`, `contact_field_values` | Tenant की अपनी fields (City, Order ID…) |
| `segments` | Filter rules (जैसे "Delhi + VIP tag") |
| `notes` | Contact पर agent के notes |
| `quick_replies` | Saved replies |

### Campaign / Automation Tables
| Table | क्या रखेगी |
|---|---|
| `campaigns` | Template, audience, schedule time, status |
| `campaign_recipients` | हर contact का delivery status |
| `chatbot_flows`, `flow_nodes` | Chatbot का flow (JSON) |
| `auto_replies` | Keyword → reply rules |

### System Tables
`api_keys`, `outgoing_webhooks`, `audit_logs`, `jobs`, `failed_jobs`, `notifications`

### Performance
- `messages` सबसे बड़ी table होगी → `(tenant_id, conversation_id, created_at)` पर index
- पुराने messages का archive/partition बाद में
- Counts (जैसे unread) Redis cache में

---

## 4. Multi-Tenant Architecture

### चुना गया तरीका: Single Database + `tenant_id`
सभी tenants एक ही database में, हर row पर `tenant_id`।

| तरीका | फ़ायदा | नुकसान |
|---|---|---|
| **Single DB + tenant_id (चुना)** | आसान, सस्ता, एक migration, beginner-friendly | Code में ध्यान रखना होगा कि data mix न हो |
| हर tenant का अलग DB | पूरी isolation | हज़ारों databases संभालना बहुत मुश्किल |

### Data mix होने से कैसे बचाएँगे
1. **`BelongsToTenant` trait** — हर tenant model पर लगेगा। यह:
   - हर query में अपने-आप `WHERE tenant_id = current tenant` जोड़ देगा (Global Scope)
   - नई row बनाते समय अपने-आप `tenant_id` भर देगा
2. **`SetCurrentTenant` middleware** — login user का current workspace पहचान कर सेट करेगा
3. **Policies** — हर action से पहले check: "क्या यह record इसी tenant का है?"
4. **Queue Jobs** — हर job के अंदर tenant_id साथ जाएगा, ताकि background में भी सही tenant चले
5. **Tests** — Tenant A, Tenant B का data कभी न देख पाए — इसका automated test

### Tenant कैसे पहचाना जाएगा
- Web app: login user + session में चुना हुआ workspace (एक user कई workspaces में हो सकता है)
- WhatsApp webhook: आए हुए `phone_number_id` से `whatsapp_accounts` table में tenant ढूँढना
- Developer API: API key से tenant

### Roles (हर tenant के अंदर)
| Role | अधिकार |
|---|---|
| Owner | सब कुछ + billing |
| Admin | सब कुछ, billing छोड़कर |
| Manager | Campaigns, templates, contacts, reports |
| Agent | सिर्फ़ inbox — assigned chats |

---

## 5. WhatsApp API Architecture

### Official Meta WhatsApp Cloud API
WATI और AiSensy यही use करते हैं। कोई unofficial तरीका (WhatsApp Web scraping) नहीं — उससे number ban हो जाता है।

### (A) Number जोड़ना — Embedded Signup
1. Platform owner (आप) Meta पर एक **Meta App** बनाते हैं और **Tech Provider** बनते हैं
2. Tenant "Connect WhatsApp" button दबाता है → Facebook popup खुलता है
3. Tenant अपना Business + number verify करता है
4. Laravel को code मिलता है → उससे token, WABA ID, phone_number_id निकाल कर `whatsapp_accounts` में **encrypted** सेव
5. App का webhook उस WABA पर subscribe हो जाता है

### (B) Message भेजना (Outgoing)
```
Agent "Send" दबाता है
 → Controller message को DB में "queued" status के साथ सेव करता है
 → SendWhatsAppMessageJob Redis queue में
 → Worker: POST https://graph.facebook.com/{version}/{phone_number_id}/messages
 → Meta से wa_message_id मिला → status "sent"
 → Fail होने पर retry (backoff के साथ), फिर भी fail तो "failed" + कारण
```

### (C) Message पाना (Incoming Webhook)
```
Meta → POST /webhooks/whatsapp
 1. X-Hub-Signature-256 verify (नकली request रोकने के लिए)
 2. Raw payload `webhook_events` में सेव
 3. तुरंत 200 OK लौटाना (Meta को इंतज़ार नहीं कराना)
 4. ProcessWebhookJob queue में:
    - phone_number_id से tenant ढूँढना
    - contact ढूँढना / नया बनाना
    - conversation update, message सेव
    - Status updates (delivered/read/failed) पुराने message पर लगाना
    - Chatbot/auto-reply rules चलाना
    - Reverb से inbox को live event भेजना
 5. Duplicate webhook आए तो wa_message_id से पहचान कर ignore (idempotency)
```

### (D) WhatsApp के ज़रूरी नियम जिन्हें system संभालेगा
- **24-घंटे window:** ग्राहक के आख़िरी message के 24 घंटे तक free-form message; उसके बाद **सिर्फ़ approved template**
- **Templates:** Marketing / Utility / Authentication category; Meta से approval ज़रूरी; status webhook से sync
- **Rate limits / messaging tiers:** Campaign workers per-number throttle करेंगे
- **Opt-in / Opt-out:** "STOP" जैसे replies पर contact opt-out; opt-out वालों को campaign नहीं
- **Pricing:** Meta per-message charge करता है → tenant के wallet से कटौती, platform अपना margin जोड़ सकता है
- **Quality rating:** नंबर की quality पर नज़र, गिरने पर tenant को alert

### (E) Campaign / Broadcast
```
Campaign schedule → Scheduler time पर start
 → audience के contacts को chunks (जैसे 500-500) में बाँटना
 → हर chunk के लिए jobs (Redis rate limiter के साथ)
 → campaign_recipients में हर contact का status
 → Live report: sent / delivered / read / failed / replied
```

### (F) Code design
- `WhatsAppClient` — Meta API से बात करने वाली अकेली class (HTTP calls यहीं)
- `WhatsAppService` — business logic (window check, wallet check, message सेव)
- बाद में दूसरा provider (जैसे 360dialog) जोड़ना हो तो सिर्फ़ नया Client बनाना होगा

---

## 6. CRM Architecture

| Feature | कैसे काम करेगा |
|---|---|
| Contacts | Phone number (E.164 format, जैसे +919876543210) tenant में unique; incoming message से अपने-आप बनेगा |
| Import / Export | CSV upload → queue job → validation report (कितने सही, कितने ग़लत) |
| Tags | Many-to-many; bulk tag लगाना |
| Custom Fields | Tenant अपनी fields बनाए; template variables में use (`{{city}}`) |
| Segments | Saved filters → campaign audience |
| Team Inbox | Open / Pending / Resolved; agent assign; round-robin auto-assign; unread count |
| Notes & Activity | हर contact की timeline (messages, notes, tags, campaigns) |
| Opt-in tracking | कब और कहाँ से consent मिला |
| Integrations (बाद में) | Shopify, WooCommerce, Google Sheets, Zapier — outgoing webhooks + API |

---

## 7. Admin Panel Architecture (Super Admin — आप)

- **अलग area:** `/admin` routes, अलग `AdminLayout`, `is_super_admin` flag + अलग middleware
- Tenant data देखने के लिए tenant scope जान-बूझकर हटाया जाएगा — सिर्फ़ admin area में

| Section | काम |
|---|---|
| Dashboard | कुल tenants, active subscriptions, आज के messages, revenue |
| Tenants | List, suspend/activate, plan बदलना, usage देखना |
| Impersonate | किसी tenant की problem देखने के लिए "Login as" (audit log में दर्ज) |
| Plans | Limits (contacts, agents, numbers, campaigns) और कीमत |
| Billing | Payments, invoices, wallet recharge, refunds |
| Message Pricing | Meta rate + आपका margin, देश के हिसाब से |
| System | Horizon (queues), failed jobs, webhook logs, error logs |
| Settings | Meta App credentials, payment gateway keys, email settings |
| Audit Logs | किसने क्या बदला |

---

## 8. Security Architecture

| ख़तरा | बचाव |
|---|---|
| ग़लत login | Strong passwords (hashing), login rate limit, **2FA**, email verification |
| एक tenant दूसरे का data देखे | Global tenant scope + Policies + automated tests |
| Agent को ज़्यादा अधिकार | Roles & permissions (spatie), हर action पर check |
| WhatsApp token चोरी | DB में **encrypted** (Laravel `encrypted` cast), logs में कभी नहीं |
| नकली webhook | `X-Hub-Signature-256` HMAC verify |
| Form attacks (XSS, CSRF, SQL injection) | Laravel CSRF tokens, Eloquent (prepared queries), React अपने-आप escape करता है, FormRequest validation |
| API abuse / spam | Rate limiting (Redis) per user, per tenant, per API key |
| ख़तरनाक file upload | Type + size check, private storage, signed URLs |
| Secrets leak | `.env` में keys, Git में कभी नहीं |
| Data loss | रोज़ automatic DB backup, restore test |
| Network | HTTPS ज़रूरी, secure cookies, security headers |
| किसने क्या किया | `audit_logs` (login, settings change, impersonation, deletes) |
| Privacy | Opt-out मानना, contact data delete/export की सुविधा (DPDP Act / GDPR) |

---

## 9. आगे का Roadmap (अनुमानित Steps)

1. ✅ Architecture (यह document)
2. Laravel 13 + React starter kit install, MySQL/Redis connect
3. Database migrations + models (tenancy foundation)
4. Auth + Workspace + Team roles
5. Super Admin panel की नींव + Plans
6. Meta App setup + WhatsApp number connect (Embedded Signup)
7. Webhook + message receive/send
8. Team Inbox (realtime)
9. Contacts CRM (tags, fields, import)
10. Templates
11. Campaigns / Broadcast
12. Chatbot / Auto-replies
13. Billing + Wallet + Payment gateway
14. Developer API + Webhooks
15. Testing, security hardening, deployment (VPS + Supervisor + SSL)
