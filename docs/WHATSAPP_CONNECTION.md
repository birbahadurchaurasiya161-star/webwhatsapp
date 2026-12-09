# WhatsApp Cloud API Connection (Step 23)

हर workspace (tenant) अपना **WhatsApp Business Account (WABA)** Meta के official Cloud API से जोड़ता है।
कोई unofficial API / scraping नहीं। कोई Meta approval अपने-आप मिला हुआ नहीं माना जाता — जो status Meta लौटाता है वही save और दिखाया जाता है।

> अभी बना: **manual connection** (Meta developer test setup / system user token)।
> Webhooks (C) Step 24 में बने — [WHATSAPP_WEBHOOKS.md](WHATSAPP_WEBHOOKS.md)।
> Messaging (D) Step 25 में — [WHATSAPP_MESSAGING.md](WHATSAPP_MESSAGING.md); Templates Step 26 में — [WHATSAPP_TEMPLATES.md](WHATSAPP_TEMPLATES.md)।
> On hold (user के कहने पर): Embedded Signup (B), Campaigns।

---

## 1. Meta Developer App Configuration (platform owner, एक बार)

1. https://developers.facebook.com → **Create App** → type **Business** → product **WhatsApp** जोड़ो।
2. `backend/.env` में (git में कभी नहीं):
   ```
   META_APP_ID=...
   META_APP_SECRET=...            # appsecret_proof + debug_token के लिए
   META_WEBHOOK_VERIFY_TOKEN=...  # WhatsApp webhooks verification (docs/WHATSAPP_WEBHOOKS.md)
   META_GRAPH_VERSION=v23.0
   ```
3. Integrations → WhatsApp → **Setup guide** में checklist दिखती है (secret की value कभी नहीं, सिर्फ़ "set / not set")।

## 2. Meta Test Setup से Integration Test (पहले यही करो)

Meta App → WhatsApp → **API Setup** पर Meta एक **test phone number** (`+1 555 …`) और test WABA देता है।

| Item | कहाँ मिलेगा |
|---|---|
| WABA ID | API Setup → "WhatsApp Business Account ID" |
| Phone number ID | API Setup → "Phone number ID" |
| Temporary access token | API Setup → "Generate access token" (~24 घंटे) |
| Test recipients | API Setup → "To" → अधिकतम **5 verified numbers** |

**Command line (कुछ save नहीं होता):**
```
# backend/.env (local only)
WHATSAPP_TEST_WABA_ID=
WHATSAPP_TEST_PHONE_NUMBER_ID=
WHATSAPP_TEST_ACCESS_TOKEN=
WHATSAPP_TEST_RECIPIENT=        # 5 verified recipients में से एक, जैसे 9198xxxxxxxx

php artisan whatsapp:smoke-test          # token, permissions, WABA, numbers
php artisan whatsapp:smoke-test --send   # hello_world template भी भेजो
```

**UI से:** Integrations → WhatsApp → **Connect account** → WABA ID + (optional) phone number ID + token।
Test number पर **"Meta test number"** badge दिखता है।

Test number की सीमाएँ: सिर्फ़ verified recipients को, सिर्फ़ approved templates (जैसे `hello_world`) से conversation शुरू; production में इस्तेमाल नहीं।

## 3. Access Tokens और Permissions

| Token | Expiry | कब |
|---|---|---|
| Temporary (User) | ~24 घंटे | सिर्फ़ quick test — UI warning दिखाता है |
| **System User** (Business Settings → System users → Generate token) | Never | Own WABA के लिए ongoing use |
| Business Integration System User (Embedded Signup) | Never | Customer self-service (Phase B, on hold) |

Required permissions: `whatsapp_business_management`, `whatsapp_business_messaging`।

Connect पर `debug_token` से जाँच:
- token valid है?
- इसी platform के app का है? (दूसरे app का → reject)
- दोनों permissions हैं?
- `granular_scopes` में यही WABA shared है?
- Phone number ID (दिया हो तो) इसी WABA का है?

## 4. Connection Status और Health Check

- **Check now** (UI) और रोज़ **02:30** `whatsapp:check-accounts`।
- जाँच: token valid / expiry, permissions, account review, business verification, हर number का status / quality / messaging limit / display name status।
- Account status: `active`, `error` (= Needs reconnect), `restricted` (review REJECTED), `disconnected`।
- Token रद्द / expired → status `error` + connect करने वाले को **एक बार** email (`WhatsAppReconnectRequired`)।
- Meta outage (5xx / rate limit) → account `active` रहता है, सिर्फ़ warning।
- Token 3 दिन में expire → warning।
- Meta पर हट चुका number → `disconnected`।

## 5. Secure Token Storage

- `access_token` और `two_step_pin` Laravel `encrypted` cast (APP_KEY) से DB में; model में `hidden`।
- API response में कभी नहीं — सिर्फ़ `has_token: true/false`।
- UI में token field `type=password`, कभी दोबारा नहीं दिखता।
- हर Graph call पर `appsecret_proof`।
- Logs में सिर्फ़ path (query string, token, proof नहीं)।

## 6. Disconnect और Reconnect

- **Reconnect:** वही WABA, नया token → फिर से पूरी जाँच, status `active`, error साफ़।
- **Disconnect:** Meta पर `subscribed_apps` DELETE → token और PIN DB से मिटाओ → numbers `disconnected` + soft delete → account soft delete।
  पुरानी chats / contacts / leads रहते हैं। वही workspace दोबारा connect करे तो पुरानी rows restore होती हैं।

## 7. API Errors और Logs

`whatsapp_api_logs` (30 दिन, फिर daily command हटाता है): operation, method, endpoint (path), HTTP status, success, error kind (`auth/rate/transient/policy/recipient/invalid/config`), Meta error code, message, `fbtrace_id`, duration।
UI: **API logs** modal (Errors only filter)। Meta support से बात के लिए `fbtrace_id` काम आता है।

## 8. Tenant-wise Account Mapping

- `waba_id` और `phone_number_id` पूरे platform पर **unique** — एक WABA / number दो workspaces में नहीं।
- दूसरे workspace का WABA connect करने पर: *"already connected to another workspace"*।
- सब queries `BelongsToTenant` scope से; दूसरे tenant का record → 404।
- Permissions: `whatsapp.view` (देखना — Owner/Admin/Manager), `whatsapp.manage` (connect/disconnect/check/logs — Owner/Admin)। Agent को कुछ नहीं।

## 9. API

| Method | Path | Permission |
|---|---|---|
| GET | `/api/v1/whatsapp-accounts` (+ `meta.setup`, `meta.abilities`) | whatsapp.view |
| GET | `/api/v1/whatsapp-accounts/{id}` | whatsapp.view |
| POST | `/api/v1/whatsapp-accounts` `{waba_id, access_token, phone_number_id?}` | whatsapp.manage |
| POST | `/api/v1/whatsapp-accounts/{id}/reconnect` `{access_token}` | whatsapp.manage |
| POST | `/api/v1/whatsapp-accounts/{id}/health-check` | whatsapp.manage |
| GET | `/api/v1/whatsapp-accounts/{id}/logs?failed=1` | whatsapp.manage |
| DELETE | `/api/v1/whatsapp-accounts/{id}` | whatsapp.manage |
| POST | `/api/v1/whatsapp-numbers/{id}/register` `{pin}` | whatsapp.manage |
| POST | `/api/v1/whatsapp-numbers/{id}/default` | whatsapp.manage |

---

## 10. (अलग से) Customer Self-Service: Embedded Signup + Tech Provider

Manual token तरीका **हमारे अपने** test / own WABA के लिए ठीक है। SaaS customers से token copy-paste करवाना सही नहीं — इसके लिए Meta का **Embedded Signup** है (Phase B, **on hold**)।

**Embedded Signup कैसे चलता है:** customer "Connect WhatsApp" दबाता है → Meta popup में login → अपना Business portfolio / WABA / number चुनता या बनाता है → OTP से number verify → हमें `code` + WABA ID + phone number ID मिलते हैं → backend code को business integration token में बदलता है (`completeSignup()` — provider layer में पहले से है)।

**Tech Provider बनने की requirements (Meta तय करता है, हम मान कर नहीं चलते):**
1. **Business Verification** — हमारे (platform के) Meta Business portfolio की।
2. **App Review / Advanced Access** — `whatsapp_business_management`, `whatsapp_business_messaging` (और ज़रूरत हो तो `business_management`) के लिए; screencast + use-case।
3. **Tech Provider onboarding** — App Dashboard में WhatsApp → Tech Provider steps, Meta की terms स्वीकार।
4. **Facebook Login for Business configuration** → Embedded Signup का **Configuration ID** (`WHATSAPP_EMBEDDED_SIGNUP_CONFIG_ID`)।
5. App **Live mode** में, Privacy Policy / Terms URLs, app icon, data deletion URL।
6. Webhooks (बन चुके — WHATSAPP_WEBHOOKS.md) — app-level callback URL सभी customers के WABA के लिए एक ही।
7. Billing: customer का अपना payment method (WABA पर) या partner-led billing (Solution Partner — अलग प्रक्रिया)।
8. Limits: नए customers शुरू में Meta के messaging limit tiers और ~2 phone numbers की सीमा में; business verification के बाद बढ़ते हैं।

इनमें से हर approval Meta देता है; हमारा code तब तक "not available yet" दिखाता है जब तक config set न हो, और customer के account / number का जो status Meta बताए वही दिखाता है।
