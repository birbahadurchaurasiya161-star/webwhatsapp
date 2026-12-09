# WhatsApp Cloud API Webhooks (Step 24 / Phase C)

Meta → हमारा server: आने वाले messages, delivery status (sent / delivered / read / failed), template / number / account updates।
Official Meta flow के अनुसार: verification challenge, `X-Hub-Signature-256`, तुरंत 200, बाकी काम queue में, idempotent processing।

```
Meta ──POST (signed)──▶ WhatsAppWebhookController ──▶ webhook_events (dedupe) ──▶ 200 "EVENT_RECEIVED"
                                                            │
                                                            ▼  queue (redis)
                                               ProcessWhatsAppWebhook job
                                   WABA → workspace mapping → CurrentTenant::runAs()
                                                            │
                                                            ▼
                                             WhatsAppWebhookProcessor
              contacts · conversations · messages · message_status_events · templates · numbers · account
```

## 1. Setup (Meta App Dashboard)

1. `backend/.env` (git में कभी नहीं): `META_APP_SECRET`, `META_WEBHOOK_VERIFY_TOKEN` (कोई भी लंबी random string)।
2. App Dashboard → **WhatsApp → Configuration → Webhook → Edit**:
   - Callback URL: `https://<your-domain>/api/v1/webhooks/meta/whatsapp` (public **HTTPS** ज़रूरी; local के लिए tunnel जैसे ngrok / cloudflared)
   - Verify token: वही `META_WEBHOOK_VERIFY_TOKEN`
3. **Webhook fields** subscribe करो: `messages`, `message_template_status_update`, `phone_number_quality_update`, `phone_number_name_update`, `account_review_update`, `account_update`।
4. हर WABA के लिए app subscribe — Connect करते समय अपने-आप (`POST /{WABA_ID}/subscribed_apps`)।
5. Queue worker चलना चाहिए: `php artisan queue:work` (production में Supervisor / systemd)।
6. Scheduler: `php artisan schedule:work` (retry + prune हर 15 मिनट)।

Integrations → WhatsApp → **Setup guide** में callback URL और fields दिखते हैं।

## 2. Verification Endpoint

`GET /api/v1/webhooks/meta/whatsapp?hub.mode=subscribe&hub.verify_token=…&hub.challenge=…`
token `hash_equals` से मिले तो `hub.challenge` (text/plain, 200), वरना 403। Verify token set न हो तो हमेशा 403।

## 3. Signature Verification

Meta हर POST को **app secret** से HMAC-SHA256 sign करता है → header `X-Hub-Signature-256: sha256=<hex>`।
Raw body पर `hash_hmac` + `hash_equals` (timing-safe)। Header न हो / गलत हो / app secret set न हो → **403, कुछ save नहीं**।

## 4. Incoming Messages

- `metadata.phone_number_id` → उसी WABA का connected number।
- Contact: `wa_id` / phone (E.164) / BSUID से मौजूदा contact; नहीं तो नया (`source = whatsapp`, नाम = WhatsApp profile name)। CRM में रखा नाम कभी overwrite नहीं।
- Conversation: उस contact + number की आख़िरी conversation; resolved / closed हो तो फिर **open**।
- Message: `direction=inbound`, `status=received`, type (text, image, video, audio, document, sticker, location, contacts, interactive, reaction; quick-reply `button` → interactive; बाकी → system "Unsupported …")।
- Media: `media_id` save → `DownloadWhatsAppMedia` job file private disk पर लाता है (WHATSAPP_MESSAGING.md)।
- Reply (`context.id`) → `reply_to_message_id`।
- Conversation: preview, `last_inbound_at`, **24-घंटे window** (`window_expires_at`), `unread_count`। देर से आया पुराना message preview / window पीछे नहीं ले जाता।
- WhatsApp username वाले users (सिर्फ़ BSUID, phone नहीं) अभी skip (`skipped_no_phone`) — `contacts.phone` ज़रूरी है।

## 5. Status Updates (sent / delivered / read / failed)

- हर status `message_status_events` में (history + pricing) — `(wa_message_id, status)` unique।
- Message का status सिर्फ़ आगे बढ़ता है (`MessageStatus::canAdvanceTo`): read के बाद delivered आए तो status read ही; delivered/read के बाद failed नहीं।
- Timestamps: `sent_at / delivered_at / read_at / failed_at` — असली समय; read पहले आए तो delivered/sent उसी से भरे, बाद में असली (पहले का) समय आए तो वह।
- Failed: `error_code` + "title: details"। Pricing: `pricing_category`, `billable`।
- Message हमारे पास अभी नहीं (Phase D से पहले / out of order) → सिर्फ़ history में (`message_id = NULL`)।
- History insert + message update **एक transaction** में — बीच में error हो तो retry पूरा दोबारा चलता है।

## 6. Duplicate Events (Idempotency)

| परत | कैसे |
|---|---|
| Webhook delivery | `webhook_events (source, external_id)` unique; `external_id = wa:sha256(WABA + field + value)` — Meta का retry = वही payload = insert ignore |
| Incoming message | `messages.wa_message_id` unique (+ race में `UniqueConstraintViolationException` → duplicate) |
| Status | `message_status_events (wa_message_id, status)` unique |
| Job दोबारा | `processed` / `ignored` event skip |

## 7. Queue Jobs

`ProcessWhatsAppWebhook` — `tries = 5`, backoff 10s / 1m / 5m / 15m। Controller सिर्फ़ store + dispatch (Meta को ~तुरंत 200; Meta 200 न मिलने पर खुद retry करता है)।
Processed होने के बाद `webhook_events.payload` से message text हटाकर सिर्फ़ summary (data minimization)।

## 8. Failure Logs और Retry

- Job की आख़िरी fail → `status = failed`, `error`, `attempts`; payload retry के लिए रहता है।
- `php artisan whatsapp:retry-webhooks` (हर 15 मिनट): failed (attempts < 15) + 15 मिनट से अटके received / processing events फिर queue में; 30 दिन पुराने processed / ignored हटाओ। `--id=…` से कोई खास event।
- UI: Integrations → WhatsApp → **Webhook events** (whatsapp.manage): पिछले 24 घंटे का हिसाब, last received, Failed only filter, **Retry** button।
- Signature fail → `Log::warning` (DB में कुछ नहीं — spam से table न भरे)।

## 9. Tenant Mapping (secure)

- Payload का कोई tenant id नहीं माना जाता। `entry.id` (WABA ID) → `whatsapp_accounts.waba_id` (platform-wide unique) → एक ही workspace।
- `metadata.phone_number_id` उसी account का number होना चाहिए — दूसरे workspace का number → **ignored**।
- Disconnected (soft-deleted) account → ignored।
- Processing `CurrentTenant::runAs()` में — सारी queries उसी tenant तक।
- Webhook events UI हर query में `tenant_id = current tenant`।

## Testing

```
php vendor/bin/pest tests/Feature/WhatsApp/WhatsAppWebhookTest.php
```
Live: Meta App Dashboard → WhatsApp → Configuration → webhook field के आगे **Test** (sample payload), या test number पर reply भेजो।
Meta के sample payloads में WABA / phone number id नकली होते हैं → हमारे यहाँ "ignored" (सही व्यवहार)।
