# WhatsApp Messaging (Step 25 / Phase D)

Official WhatsApp Cloud API से text और media भेजना, आई media लेना, history और असली delivery status दिखाना।
कोई नकली status / demo success नहीं — हर status या तो हमारी queue का है (`queued`) या Meta का।

```
Inbox (React) ──POST /whatsapp/conversations/{id}/messages──▶ WhatsAppMessagingService
   नियम जाँच (window, opt-out, number, account) → message "queued" → SendWhatsAppMessage job (redis)
        job: media upload (POST /{phone_number_id}/media) → POST /{phone_number_id}/messages → wamid → "accepted"
Meta webhooks (Step 24) ──▶ sent ✓ → delivered ✓✓ → read (नीले ✓✓) / failed (कारण + code)
Incoming media: webhook → message (media_id) → DownloadWhatsAppMedia job → private disk
```

## 1. Text भेजना
`POST /api/v1/whatsapp/conversations/{ulid}/messages` `{text, reply_to?}` (permission `inbox.reply`)
- 4,096 characters तक; link हो तो `preview_url: true`।
- `reply_to` → Meta `context.message_id` (customer को quoted reply दिखता है)।

## 2. Media भेजना (image, document, video, audio, sticker)
Multipart `file` + optional `caption`। Job पहले Meta पर upload करता है (`media_id` save — retry पर दोबारा upload नहीं), फिर message।
Document पर filename जाता है; caption सिर्फ़ image / video / document पर (Meta audio / sticker पर caption नहीं लेता)।

## 3. Incoming Media
Webhook से `media_id` आता है → `DownloadWhatsAppMedia` job: `GET /{media_id}` → short-lived URL (~5 मिनट) → उसी token से download → **sha256 जाँच** → `storage/app/private/whatsapp/{tenant}/inbound/…`।
Meta पर media उपलब्ध न रहे / बहुत बड़ी हो → "unavailable" (कारण के साथ)। Retryable errors पर 4 कोशिशें।

## 4. Message History
`GET /api/v1/whatsapp/conversations/{ulid}?before={id}` — 50 messages / page, पुराने "Load older" से।
Files private: `GET /api/v1/whatsapp/messages/{id}/media` — login + उस chat को देखने की permission;
`X-Content-Type-Options: nosniff`, sandbox CSP; image / video / audio inline, documents download।

## 5. Delivery Status (सिर्फ़ असली)
| Status | कहाँ से | UI |
|---|---|---|
| queued | हमारी queue (अभी Meta को नहीं गया) | 🕓 Sending… |
| accepted | Cloud API ने request ली (wamid मिला) — यह "sent" नहीं | 🕓 Accepted |
| sent / delivered / read | Meta webhook | ✓ / ✓✓ / नीले ✓✓ (hover पर समय) |
| failed | API error या Meta webhook | लाल "Failed" + कारण + Meta code |

Status कभी पीछे नहीं जाता। Send पूरा होने से पहले आया webhook (race) wamid मिलते ही लागू होता है (`applyRecordedStatuses`)।

## 6. API Error Handling
`MetaErrorClassifier` → kind:
- **rate / transient** (429, 5xx, 131000, 130429 …) → job backoff के साथ दोबारा (15s / 1m / 5m), फिर failed
- **policy / recipient / invalid** (131047 window, 131026 undeliverable, 131051 …) → तुरंत failed + साफ़ English कारण
- **auth** (190, 401) → failed + account "Needs reconnect" + connect करने वाले को एक email
हर call `whatsapp_api_logs` में (operation `send_message`, `download_media`; message text नहीं, सिर्फ़ path / status / code / fbtrace_id)।

## 7. Media Size और Type Validation
Extension पर भरोसा नहीं — file की **असली bytes** (`finfo`) से MIME। Meta की सीमाएँ (`config/whatsapp.php → media`):

| Type | MIME | Max |
|---|---|---|
| image | image/jpeg, image/png | 5 MB |
| video | video/mp4, video/3gpp | 16 MB |
| audio | audio/aac, amr, mpeg, mp4, ogg | 16 MB |
| document | pdf, txt, doc(x), xls(x), ppt(x) | `WHATSAPP_MAX_DOCUMENT_MB` (default 25, Meta max 100) |
| sticker | image/webp | 500 KB |

## 8. Conversation Rules / Messaging Window
भेजने से पहले (और job में दोबारा, क्योंकि queue में रहते हालात बदल सकते हैं):
- **24-घंटे customer service window**: customer के आख़िरी message से 24 घंटे तक ही free-form; उसके बाद सिर्फ़ approved template (Templates module — on hold)।
- Contact **opted out** → कुछ नहीं भेजते।
- Number disconnected / account "Needs reconnect" / Meta ने restrict या ban किया / platform Meta app configured नहीं → साफ़ कारण, API call नहीं।
- Reply हमेशा **उसी business number** से जिस पर customer ने लिखा (window number-wise होती है)।

## 9. Tenant-wise Number Selection
- Inbox में workspace के सारे numbers (default पहले); "All numbers" या किसी एक number से filter।
- हर conversation अपने number से जुड़ी ("via +1 555…"); भेजना उसी number से।
- Default number (Integrations में "Make default") नई chats / templates के लिए (Templates module में)।
- Visibility: `inbox.view_all` → सारी chats; `inbox.view_assigned` → सिर्फ़ assigned (बाकी 404); दूसरे workspace का कुछ नहीं।

## Live test (Meta test number)
1. Integrations → WhatsApp connect (Step 23) + webhook set (Step 24) + `php artisan queue:work`।
2. अपने verified recipient phone से test number पर "Hi" भेजो → Inbox में chat आएगी (window खुलती है)।
3. Reply / photo / PDF भेजो → Accepted → ✓ → ✓✓ → नीले ✓✓ (phone पर पढ़ने के बाद)।
