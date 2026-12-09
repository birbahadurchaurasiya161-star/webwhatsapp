# Facebook Lead Ads Integration (Official Meta API)

Customer के Facebook / Instagram **Instant Form** (Lead Ad) से भरी हर lead कुछ सेकंड में CRM में आ जाती है:
- Source "Facebook" और UTM (`facebook / paid_social / campaign`) के साथ
- form, ad और campaign की details के साथ
- duplicate check होता है
- form का auto-assign लागू होता है

सिर्फ़ **official Meta Graph API + Webhooks** इस्तेमाल होते हैं। कोई scraping, unofficial API या password नहीं।

---

## 1. Architecture

```
Tenant Admin ──"Connect Facebook"──► Facebook Login (OAuth dialog, हमारी Meta App)
   ◄── /integrations/facebook/callback?code&state (frontend)
   POST code+state → backend:
       state जाँच (cache, 10 मिनट, इसी user + workspace से बँधा)
       code → user token → long-lived (~60 दिन) → debug_token (app_id + scopes जाँच)
       /me/accounts → हर Page का Page token  → facebook_pages.access_token (encrypted)
   "Receive leads" → POST /{page}/subscribed_apps?subscribed_fields=leadgen
                     GET  /{page}/leadgen_forms → facebook_lead_forms

नई lead ──Meta──► POST /api/v1/webhooks/meta/leadgen
   X-Hub-Signature-256 (App Secret HMAC) ✔ → webhook_events (unique leadgen:{id}) → 200 तुरंत
   Queue: ProcessFacebookLeadgen
       page_id → उस page को subscribe करने वाले हर workspace (CurrentTenant::runAs)
       form बंद? → skip
       GET /{leadgen_id}?fields=… (Page token + appsecret_proof)
       FacebookLeadImporter → duplicate check → Lead
```

| हिस्सा | File |
|---|---|
| Graph client (appsecret_proof, errors, signed_request, signature) | `app/Services/Meta/MetaGraph.php`, `MetaGraphException.php` |
| OAuth, pages, forms, health, disconnect | `app/Services/Meta/FacebookConnectionService.php` |
| Lead mapping + duplicate | `app/Services/Meta/FacebookLeadImporter.php` |
| Webhook / deauthorize / data deletion | `app/Http/Controllers/Api/V1/Webhooks/MetaWebhookController.php` |
| Tenant API | `app/Http/Controllers/Api/V1/Tenant/FacebookLeadAdsController.php` |
| Queue jobs | `app/Jobs/ProcessFacebookLeadgen.php`, `app/Jobs/ImportFacebookFormLeads.php` |
| रोज़ token check | `php artisan facebook:check-connections` (03:30) |
| UI | `frontend/src/pages/app/IntegrationsPage.tsx`, `FacebookCallbackPage.tsx` |

### Database बदलाव (क्यों)

| Table / column | क्यों |
|---|---|
| `facebook_pages` (unique tenant+page_id, index page_id) | Webhook में सिर्फ़ `page_id` आता है। उससे workspace(s) का indexed lookup होता है। हर page का अपना encrypted token और subscription status यहीं रहता है। |
| `facebook_lead_forms` | हर form का on/off, auto-assign और leads/duplicates की गिनती। |
| `leads.external_source`, `leads.external_id` (unique with tenant_id) | Meta webhook retry करता है और "Import" भी वही leads दोबारा लाता है। यह unique key पक्का करती है कि एक Facebook lead कभी दो बार न बने। |

Connection की details मौजूदा `integrations` table में रहती हैं (`provider = facebook_lead_ads`):
- `credentials`: user token, `encrypted:array` cast से।
- `settings`: FB user, scopes और expiry।

---

## 2. Tenant isolation

- हर workspace अपना Facebook account अलग से जोड़ता है। उसके pages, forms और tokens उसी `tenant_id` पर रहते हैं (TenantScope)।
- API के `{page}` / `{form}` ids route-model binding से resolve होते हैं। दूसरे workspace का id मिलने पर **404** मिलता है।
- Assignee के लिए `ActiveTenantMember` rule है, यानी सिर्फ़ इसी workspace का active member assign हो सकता है।
- OAuth `state` server-side cache में workspace और user दोनों से बँधा है। इसलिए किसी और का link अपने workspace में इस्तेमाल नहीं हो सकता।
- **एक ही Page दो workspaces में भी जुड़ सकता है** (जैसे agency और client)। तब lead दोनों को मिलती है, और हर एक अपने **अपने** Page token से fetch करता है। Disconnect करने पर Meta से subscription सिर्फ़ तब हटती है जब कोई और workspace उस page पर subscribed न हो।
- सारे endpoints पर `integrations.manage` permission ज़रूरी है (Owner / Admin)।

---

## 3. Security

| खतरा | बचाव |
|---|---|
| Token चोरी (DB dump) | Page token और user token `encrypted` cast में रहते हैं (APP_KEY)। API response और logs में कभी नहीं आते (Hidden)। |
| Token URL logs में | Token `Authorization: Bearer` header में जाता है, query string में नहीं। |
| चोरी हुए token का गलत इस्तेमाल | हर call में `appsecret_proof` जाता है। App Dashboard → Advanced में **"Require App Secret"** चालू रखें। |
| नकली webhook | `X-Hub-Signature-256` की HMAC (raw body, App Secret) से जाँच होती है, `hash_equals` से। गलत होने पर 403। |
| Webhook replay / retry | `webhook_events (source, external_id)` unique है, और `leads` पर external_id भी unique है। |
| OAuth CSRF | Random 48-char `state` एक बार चलता है, 10 मिनट valid है, और user + workspace से बँधा है। |
| कम permissions देकर connect | `debug_token` से granted scopes जाँचे जाते हैं। कोई ज़रूरी scope कम हो तो 422 और साफ़ message। |
| Deauthorize / deletion के नकली callback | `signed_request` की HMAC App Secret से जाँची जाती है। |

---

## 4. Duplicate detection

1. **वही Facebook lead** (`leadgen_id`) दोबारा आए → कुछ नहीं होता। यह webhook retry और "Import" दोनों के लिए सुरक्षित है।
2. **उसी phone (normalized E.164) या email की OPEN lead** पहले से मौजूद हो (`new` से `qualified` तक) →
   - नई lead नहीं बनती।
   - पुरानी lead की timeline में *"Submitted again via Facebook Lead Ad (form)"* और जवाब दर्ज होते हैं।
   - Form का `duplicates_count` बढ़ता है।
3. पुरानी lead **converted / lost** है → नई lead बनती है, क्योंकि दोबारा पूछताछ एक नया मौका है।

Field mapping:
- `full_name` / `first_name + last_name` → name
- `phone_number` → phone (workspace के देश का dial code लगाकर)
- `email` → email
- `company_name` → company
- बाकी custom सवाल → **Requirement** text ("City: Pune")

पूरा raw data `custom_attributes.facebook` में रहता है (ad, adset, campaign, platform fb/ig, form, submitted_at)।

---

## 5. Token expiry और reconnection

| Token | उम्र |
|---|---|
| Short-lived user token | ~1–2 घंटे (तुरंत exchange कर दिया जाता है) |
| Long-lived user token | ~60 दिन |
| Page token (long-lived user token से) | **Expire नहीं होता**, पर ये होने पर रद्द हो जाता है: password बदलना, app हटाना, page का role जाना, permission वापस लेना, या Meta की security reset। |
| Data access | User के आख़िरी login के ~90 दिन बाद ख़त्म होता है (`data_access_expires_at`)। उसके बाद re-login ज़रूरी है। |

Handling:
- **Webhook या Graph call में auth error** (code 190, 102, 10 या 200–299) आने पर:
  - page `error` (Needs reconnect) हो जाता है;
  - integration `error` हो जाती है;
  - lead fetch रुक जाता है।
- **Transient error** (code 1, 2, 4, 17, 32, 613 या 5xx) आने पर queue retry होता है (30s → 2m → 10m → 30m)।
- **रोज़ 03:30** `facebook:check-connections` चलता है:
  - हर Page token पर `debug_token` call होता है।
  - User token या data access 7 दिन के अंदर ख़त्म होने वाला हो तो warning दिखती है।
  - कोई problem हो तो connect करने वाले admin को **एक** email जाता है (queued; अगले reconnect तक दोबारा नहीं)।
- **Reconnect** उसी Facebook Login से होता है (`auth_type=rerequest`):
  - tokens उसी जगह update होते हैं;
  - पहले subscribed pages फिर से subscribe होते हैं;
  - Form settings और गिनती बनी रहती हैं।
- Token टूटे रहने के दौरान छूटी leads के लिए form का **"Import"** button है। वह `GET /{form_id}/leads` से हाल की ~200 leads लाता है, बिना duplicate बनाए।

---

## 6. Meta Developer App setup (Platform admin — एक बार)

1. <https://developers.facebook.com> → **My Apps → Create App** → use case **"Other"** → type **Business**। App को अपने **Business Portfolio** से जोड़ें।
2. **Add product → Facebook Login for Business** (या Facebook Login):
   - Valid OAuth Redirect URIs में डालें: `https://app.yourdomain.com/integrations/facebook/callback` (यह `FRONTEND_URL` से मिलना चाहिए)।
   - Client OAuth login ON, Web OAuth login ON, **Enforce HTTPS** ON।
3. **Add product → Webhooks** → object **Page** → Subscribe:
   - Callback URL: `https://api.yourdomain.com/api/v1/webhooks/meta/leadgen`
   - Verify token: `.env` वाला `META_WEBHOOK_VERIFY_TOKEN`
   - **Verify and save** करें, फिर field **`leadgen`** subscribe करें।
4. **App settings → Basic**:
   - Privacy Policy URL, Terms URL, App icon और Category भरें।
   - **User data deletion → Data deletion callback URL**: `https://api.yourdomain.com/api/v1/webhooks/meta/data-deletion`
5. **Facebook Login → Settings → Deauthorize callback URL**: `https://api.yourdomain.com/api/v1/webhooks/meta/deauthorize`
6. **App settings → Advanced → Require App Secret: ON**।
7. `.env` (server पर, git में कभी नहीं):
   ```
   META_APP_ID=…
   META_APP_SECRET=…
   META_GRAPH_VERSION=v23.0        # App Dashboard वाला version
   META_WEBHOOK_VERIFY_TOKEN=…     # लंबी random string
   ```
   फिर `php artisan config:cache` चलाएँ, और **queue worker + scheduler** चालू रखें।

### Local testing
- Meta को public **HTTPS** URL चाहिए, इसलिए local webhook के लिए tunnel (जैसे ngrok / Cloudflare Tunnel) इस्तेमाल करें, या सिर्फ़ form का **Import** button चलाएँ।
- App **Development mode** में हो तो सिर्फ़ App roles (Admin / Developer / Tester) वाले लोग connect कर सकते हैं, और App Review की ज़रूरत नहीं।
- **Lead Ads Testing Tool**: <https://developers.facebook.com/tools/lead-ads-testing> → Page + form चुनें → *Create lead* → webhook आता है। *Delete lead* से दोबारा test करें।
- Automated tests (Graph API fake के साथ): `php artisan test --filter=FacebookLeadAds`

---

## 7. Permissions और App Review (Live / दूसरे businesses के लिए ज़रूरी)

Development mode में app सिर्फ़ आपकी team के लिए चलता है। Customers (दूसरे businesses) के लिए नीचे की permissions पर **Advanced Access** चाहिए, जो **App Review** से मिलता है।

| Permission | क्यों ज़रूरी | Review में क्या दिखाएँ |
|---|---|---|
| `pages_show_list` | User के Pages की list, ताकि वह चुन सके | Connect के बाद pages की list |
| `pages_read_engagement` | Page की basic जानकारी / Page token | Page का नाम और status दिखना |
| `pages_manage_metadata` | Page पर `leadgen` webhook subscribe करना (`subscribed_apps`) | "Receive leads" click करना |
| `pages_manage_ads` | Page के lead forms (`leadgen_forms`) पढ़ना | Forms की list आना |
| `leads_retrieval` | Lead का data पढ़ना (`GET /{leadgen_id}`, `/{form}/leads`) | Testing Tool से lead भेजना, फिर CRM में lead दिखना |
| `business_management` *(optional)* | Business Portfolio के pages; इसके बिना भी connect होता है | Business-owned page connect करना |

**App Review checklist:**
1. **Business Verification** पूरा हो (Business Portfolio → Security Center)। Advanced Access के लिए यह ज़रूरी है।
2. Privacy Policy में साफ़ लिखा हो कि Facebook lead data किस काम के लिए, कहाँ store होता है, कितने समय तक रहता है, और कैसे delete होता है।
3. Data deletion callback (ऊपर) काम करता हो।
4. हर permission के लिए **screencast** हो (English UI): login → connect → page चुनना → Testing Tool lead → CRM में lead। साथ में step-by-step notes।
5. Reviewer के लिए test login (अलग test workspace), और ध्यान रहे कि app Live mode में reviewable हो।
6. सिर्फ़ ज़रूरी permissions माँगें। ज़्यादा permissions माँगने पर review reject होता है।
7. **Data Use Checkup** हर साल पूरा करें, नहीं तो access बंद हो जाता है।

Customer की तरफ़ ज़रूरतें:
- Page पर **ADVERTISE या MANAGE task** हो।
- अगर page किसी Business Portfolio का है, तो **Leads Access Manager** (Business Settings → Integrations → Leads Access) में हमारी app को access मिला हो। वरना `leads_retrieval` होने के बावजूद lead fetch पर permission error आता है, और page "Needs reconnect" दिखता है।

---

## 8. API (tenant, `integrations.manage`)

| Method | Path | काम |
|---|---|---|
| GET | `/api/v1/integrations/facebook` | status, pages, forms (tokens कभी नहीं) |
| POST | `/api/v1/integrations/facebook/connect` | Facebook Login URL |
| POST | `/api/v1/integrations/facebook/callback` | `{code, state}` से tokens और pages |
| POST | `/api/v1/integrations/facebook/check` | token health अभी |
| DELETE | `/api/v1/integrations/facebook` | disconnect (leads रहती हैं) |
| POST / DELETE | `/api/v1/integrations/facebook/pages/{id}/subscribe` | leads चालू / बंद |
| POST | `/api/v1/integrations/facebook/pages/{id}/forms/sync` | forms ताज़ा करना |
| PATCH | `/api/v1/integrations/facebook/forms/{id}` | `{is_enabled?, assigned_user_id?}` |
| POST | `/api/v1/integrations/facebook/forms/{id}/import` | हाल की leads (queue, 202) |

Public (Meta, बिना login, signature से):
- `GET/POST /api/v1/webhooks/meta/leadgen`
- `POST /api/v1/webhooks/meta/deauthorize`
- `POST /api/v1/webhooks/meta/data-deletion`
- `GET /api/v1/webhooks/meta/data-deletion/{code}`
