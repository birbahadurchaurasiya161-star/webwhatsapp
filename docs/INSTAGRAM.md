# Instagram Integration (Official Instagram API with Instagram Login)

Customer अपना **Instagram Professional account** (Business या Creator) जोड़ता है। उसके बाद:
- उस account के **Direct Messages** CRM के "Instagram DMs" में आते हैं।
- हर नया व्यक्ति **Lead** बन जाता है (Source: Instagram)।
- Team 24 घंटे के अंदर CRM से ही जवाब दे सकती है।

सिर्फ़ Meta का **official API** इस्तेमाल होता है। कोई scraping, unofficial library या password नहीं।

---

## 1. Official API: क्षमताएँ और सीमाएँ (December 2026)

Meta दो official रास्ते देता है:

| रास्ता | Facebook Page चाहिए? | हमारा चुनाव |
|---|---|---|
| Instagram API with **Instagram Login** (`graph.instagram.com`) | नहीं | ✅ यही |
| Instagram API with Facebook Login (Messenger Platform) | हाँ (linked Page) | — |

Instagram Login इसलिए चुना:
- Page की ज़रूरत नहीं;
- token refresh होता है;
- यह Meta का current तरीका है।

पुराने `instagram_basic` / `instagram_manage_messages` scopes इस रास्ते में बंद हो चुके हैं। अब `instagram_business_*` scopes चलते हैं।

### मिलता है (permission के साथ)
- Account की जानकारी: username, नाम, type (BUSINESS / MEDIA_CREATOR), profile photo।
- Webhook events (`object = instagram`):

| Field | Event | CRM में |
|---|---|---|
| `messages` | text, photo / video / audio / file, shared post / reel, story mention, story reply, deleted message, echo (आपने Instagram app से भेजा) | Message + conversation |
| `message_reactions` | ❤ आदि | message पर reaction |
| `messaging_seen` | customer ने पढ़ा | हमारे messages "Seen" |
| `messaging_postbacks` | button tap | "Tapped a button" message |
| `messaging_referral` | ig.me link या Click-to-Instagram ad से आया | conversation.referral, lead के UTM |

- Sender profile (`GET /{IGSID}?fields=name,username`): **सिर्फ़ उसी व्यक्ति का जिसने आपको message किया** (उसकी सहमति)।
- Reply भेजना (`POST /me/messages`): text, customer के **आख़िरी message से 24 घंटे तक**।

### नहीं मिलता / सीमाएँ
- **Personal account नहीं चलता।** Connect के समय account type जाँचा जाता है, और personal account पर साफ़ message दिखता है।
- **Phone / email API से नहीं मिलता।** Customer chat में लिखे तो CRM उसे पहचानकर lead में भर देता है।
- **पहला message business नहीं भेज सकता** (कोई cold DM नहीं)। 24 घंटे बाद reply बंद हो जाता है।
  - 7 दिन वाला `HUMAN_AGENT` tag Meta की अलग feature approval माँगता है। यह अभी शामिल नहीं है।
- **पुरानी chat history नहीं आती।** Webhooks connect करने के बाद के messages लाते हैं।
- Media URLs Meta CDN के होते हैं और कुछ समय बाद expire हो जाते हैं। फ़ाइलें अभी download करके नहीं रखी जातीं।
- Customer के Instagram settings में **"Allow access to messages"** (Connected tools) **ON** होना ज़रूरी है।
- Instagram **Lead Ads** (Instant Forms) यहाँ नहीं आते। वे Facebook Lead Ads integration से आते हैं (`platform = ig`), देखें [FACEBOOK_LEAD_ADS.md](FACEBOOK_LEAD_ADS.md)।
- Comments, publishing और insights का data **जान-बूझकर नहीं माँगा जाता** (least privilege)।

---

## 2. Architecture

```
Admin "Connect Instagram" → instagram.com/oauth/authorize (2 scopes + state)
  ← /integrations/instagram/callback?code&state (frontend)
  POST code+state → backend:
     state जाँच (cache, 10 मिनट, इसी user + workspace से बँधा)
     code → short token (permissions जाँच) → long-lived (60 दिन)
     GET /me → account_type BUSINESS / MEDIA_CREATOR ? वरना 422
     POST /me/subscribed_apps (messages, postbacks, seen, reactions, referral)

DM ──Meta──► POST /api/v1/webhooks/meta/instagram
  X-Hub-Signature-256 ✔ → webhook_events (entry hash unique) → 200 तुरंत
  Queue: ProcessInstagramWebhook
     entry.id (IG account) → हर workspace जिसने यह account जोड़ा (CurrentTenant::runAs)
     InstagramMessagingService: conversation (IGSID) → message (mid unique) → lead
     processing के बाद webhook log से message text हटा दिया जाता है (data minimization)

CRM reply → 24h window जाँच → instagram_messages (queued) → Queue: SendInstagramMessage → POST /me/messages
  echo webhook उसी mid से मिलता है, इसलिए duplicate नहीं बनता
```

| हिस्सा | File |
|---|---|
| API client (rate limit, errors, signature, signed_request) | `app/Services/Instagram/InstagramGraph.php` |
| OAuth, eligibility, subscribe, token refresh, disconnect | `app/Services/Instagram/InstagramConnectionService.php` |
| Events → conversation / message / lead | `app/Services/Instagram/InstagramMessagingService.php` |
| Webhooks | `app/Http/Controllers/Api/V1/Webhooks/InstagramWebhookController.php` |
| Tenant API | `Tenant/InstagramController.php` (settings), `Tenant/InstagramConversationController.php` (DMs) |
| Jobs | `ProcessInstagramWebhook`, `SendInstagramMessage` |
| रोज़ token refresh / health | `php artisan instagram:check-accounts` (04:00) |
| UI | `/integrations` (Instagram card), `/instagram` (DMs), `/integrations/instagram/callback` |

### Database (नई tables, कारण सहित)

| Table | क्यों |
|---|---|
| `instagram_accounts` | हर workspace के जुड़े accounts रखने के लिए: encrypted token, expiry, subscription, auto-lead और assignee settings। Webhook routing के लिए `ig_user_id` indexed है। |
| `instagram_conversations` | एक customer (IGSID) के साथ बातचीत। इसमें lead / contact link, assignee, 24h window (`last_inbound_at`) और unread count रहते हैं। |
| `instagram_messages` | (conversation, mid) unique है, ताकि webhook retry या echo से duplicate न बने। |

**मौजूदा `conversations` / `messages` / `contacts` क्यों नहीं:** वे WhatsApp के लिए बनी हैं:
- `whatsapp_number_id` NOT NULL है;
- `contacts.phone` NOT NULL और unique है।

Instagram user के पास phone नहीं होता। उन्हें बदलने से WhatsApp की ओर जोखिम था, इसलिए अलग tables बनाईं। आगे unified inbox दोनों को एक साथ दिखा सकता है।

---

## 3. Leads और Conversations का link (जितना data उपलब्ध)

1. **पहला customer message** आने पर (अगर account की setting "Create a lead…" ON है) एक Lead बनती है:
   - नाम: profile name, न हो तो `@username`।
   - Source: Instagram। UTM: `instagram / dm`, और ad से आया हो तो `paid_social` + ad title।
   - Requirement: पहला message।
   - Assign: account की "Assign new chats to" setting वाला व्यक्ति।
   - `leads.external_id = {ig_account}:{igsid}`, इसलिए एक व्यक्ति की एक ही lead बनती है, चाहे webhook दोबारा आए।
2. **Customer chat में phone या email लिखे** (जैसे "my number is 98765 43210"):
   - lead में भर जाता है (अगर पहले खाली था);
   - timeline में "Contact details shared in Instagram chat" दर्ज होता है;
   - उसी phone / email वाला **मौजूदा Contact** मिला तो conversation उससे link हो जाती है।
3. Conversation पेज में Lead और Contact दोनों के links दिखते हैं।

---

## 4. Tenant isolation और permissions

- Accounts, conversations और messages, सबमें `tenant_id` है (TenantScope)। API ids गलत workspace के हों तो **404** मिलता है।
- Webhook को `entry.id` से सिर्फ़ उन workspaces में भेजा जाता है जिन्होंने वह account जोड़ा है। हर workspace अपने **अपने token** से profile लाता है।
  - एक account दो workspaces में भी जुड़ सकता है।
  - Disconnect करने पर Meta subscription तभी हटती है जब कोई और workspace उसे इस्तेमाल न कर रहा हो।
- Permissions:

| काम | Permission |
|---|---|
| Accounts connect / settings | `integrations.manage` |
| सारी conversations देखना | `inbox.view_all` |
| सिर्फ़ मुझे assigned | `inbox.view_assigned` |
| Reply, close / reopen | `inbox.reply` |
| Assign करना | `inbox.assign` |

Agent (बिना `view_all`) को सिर्फ़ अपनी assigned conversations दिखती हैं। बाकी खोलने पर 404 मिलता है।

---

## 5. Token expiry, disconnect और errors

| स्थिति | क्या होता है |
|---|---|
| Long-lived token (60 दिन) | रोज़ `instagram:check-accounts` चलता है। 15 दिन से कम बचे हों और token 24 घंटे से पुराना हो तो **automatic refresh** (`ig_refresh_token`) होता है। |
| Token expire या रद्द (code 190), या account Personal हो गया | Account "Needs reconnect" हो जाता है, और connect करने वाले admin को **एक** email जाता है (reconnect तक दोबारा नहीं)। |
| User ने Instagram से app हटाया | Deauthorize callback पर token मिटा दिया जाता है और status `disconnected` हो जाता है। |
| Data deletion request | Account, उसकी conversations और messages मिटाए जाते हैं। फिर `{url, confirmation_code}` लौटता है। CRM में बनी Leads workspace का business record हैं, इसलिए रहती हैं। |
| Admin "Disconnect" करे | Webhook हटता है (अगर shared नहीं)। Account, conversations और messages हटते हैं। Leads रहती हैं। |
| Reconnect | उसी account को उसी row में update किया जाता है, settings बनी रहती हैं। |

### Rate limits और errors
- हर response के `X-Business-Use-Case-Usage` / `X-App-Usage` header पढ़े जाते हैं।
  - Usage **90% या ज़्यादा** हो, या `estimated_time_to_regain_access` > 0 हो, तो उस account की calls कुछ मिनट के लिए रोक दी जाती हैं (cache)।
  - रुकने के दौरान jobs Meta को call ही नहीं करते; queue backoff से बाद में फिर कोशिश करती है।
- Error codes:
  - Rate limit (4, 17, 32, 613, 80002) और 5xx / network error → **retry** (job backoff: 20s → 1m → 5m)।
  - Auth error (190, 10, 200–299) → "Reconnect" + email।
- Users को दिखने वाले साफ़ messages:
  - 24h window बंद (code 10 / 2534022);
  - user उपलब्ध नहीं (551);
  - token expire।
- Reply endpoint: 60/minute per user throttle, 1000 characters की सीमा।

---

## 6. Meta App setup (Platform admin — एक बार)

1. Step 19 वाली Meta App (Business type) → **Add product → Instagram** → "API setup with Instagram login"।
2. वहाँ से **Instagram App ID / Secret** लें (Meta App ID से अलग)। फिर `.env` में डालें:
   ```
   INSTAGRAM_APP_ID=…
   INSTAGRAM_APP_SECRET=…
   META_WEBHOOK_VERIFY_TOKEN=…   # Facebook वाला ही
   ```
3. **Set up Instagram business login** में:
   - Redirect URL: `https://app.yourdomain.com/integrations/instagram/callback`
   - Deauthorize callback: `https://api.yourdomain.com/api/v1/webhooks/meta/instagram/deauthorize`
   - Data deletion: `https://api.yourdomain.com/api/v1/webhooks/meta/instagram/data-deletion`
4. **Configure webhooks**:
   - Callback: `https://api.yourdomain.com/api/v1/webhooks/meta/instagram`
   - Verify token: `META_WEBHOOK_VERIFY_TOKEN`
   - Fields: `messages`, `messaging_postbacks`, `messaging_seen`, `message_reactions`, `messaging_referral`
5. Queue worker और scheduler चालू रखें। `php artisan config:cache` चलाएँ।

### Local testing
- Development mode में सिर्फ़ App roles वाले Instagram testers जुड़ सकते हैं (App Roles → Instagram Testers, फिर Instagram app में invite accept करना होता है)।
- Webhook के लिए public HTTPS चाहिए (tunnel)।
- Automated tests (API fake के साथ): `php artisan test --filter=Instagram`

---

## 7. Permissions और App Review

| Permission | क्यों | Review screencast में |
|---|---|---|
| `instagram_business_basic` | account का username / type दिखाना, eligibility जाँचना | Connect करने पर account दिखना |
| `instagram_business_manage_messages` | DMs पाना, sender का नाम देखना, 24h में reply | Customer DM भेजे → CRM में दिखे → CRM से reply → Instagram में पहुँचे |

Checklist:
1. **Business Verification** (Business Portfolio → Security Center)।
2. दोनों permissions के लिए **Advanced Access** request करें, साथ में screencast (English UI) और step-by-step notes।
3. Privacy Policy में लिखा हो कि Instagram messages किस काम में आते हैं, कहाँ रखे जाते हैं, retention कितना है, और deletion कैसे होता है।
4. Deauthorize और Data deletion callbacks काम कर रहे हों।
5. Reviewer के लिए test workspace का login और एक test Instagram Professional account।
6. सिर्फ़ ये दो permissions माँगें। Comments / publishing / insights न माँगें, क्योंकि unused permissions पर review reject होता है।
7. हर साल **Data Use Checkup** पूरा करें।
8. `HUMAN_AGENT` tag (7-दिन reply) चाहिए तो Meta से अलग "Human Agent" feature request करना होगा। यह अभी लागू नहीं है।

---

## 8. API

Tenant settings (`integrations.manage`):

| Method | Path |
|---|---|
| GET | `/api/v1/integrations/instagram` |
| POST | `/api/v1/integrations/instagram/connect` |
| POST | `/api/v1/integrations/instagram/callback` `{code, state}` |
| POST | `/api/v1/integrations/instagram/accounts/{id}/check` |
| POST | `/api/v1/integrations/instagram/accounts/{id}/subscribe` |
| PATCH | `/api/v1/integrations/instagram/accounts/{id}` `{auto_create_leads?, assigned_user_id?}` |
| DELETE | `/api/v1/integrations/instagram/accounts/{id}` |

DMs (`inbox.*`):

| Method | Path |
|---|---|
| GET | `/api/v1/instagram/conversations?status=&search=&account=` |
| GET | `/api/v1/instagram/conversations/{ulid}?before={message id}` |
| POST | `/api/v1/instagram/conversations/{ulid}/messages` `{text}` |
| PATCH | `/api/v1/instagram/conversations/{ulid}` `{status?, assigned_user_id?}` |

Public (Meta, signature से):
- `GET/POST /api/v1/webhooks/meta/instagram`
- `POST /api/v1/webhooks/meta/instagram/deauthorize`
- `POST /api/v1/webhooks/meta/instagram/data-deletion`
