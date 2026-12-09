# WhatsApp Message Templates (Step 26 / Phase E — templates)

Templates Meta के WhatsApp Business Account (WABA) पर रहते हैं। **Status हमेशा Meta का** — हम कभी खुद "Approved" नहीं लिखते।
सिर्फ़ `APPROVED` template भेजा जा सकता है।

```
Templates page ──Sync──▶ GET /{waba_id}/message_templates (status, category, language, components, rejected_reason)
              ──Create─▶ POST /{waba_id}/message_templates → Meta का status (आमतौर पर PENDING)
              ──Delete─▶ DELETE /{waba_id}/message_templates?name=…&hsm_id=…
Meta webhook message_template_status_update (Step 24) ──▶ APPROVED / REJECTED (+ reason) / PAUSED / DISABLED
Inbox ──Template──▶ variables भरो → preview → POST /{phone_number_id}/messages (type: template)
```

## Requirements
| # | क्या | कहाँ |
|---|---|---|
| 1 | Approved templates की list | `/templates` page (Approved tab) + inbox picker सिर्फ़ APPROVED |
| 2 | Category / language | list columns + filters |
| 3 | Variables | `{{1}}…{{n}}` body, header में `{{1}}`, URL button के अंत में `{{1}}` |
| 4 | Header / body / footer / buttons | create: text header, body, footer, quick reply / website / phone buttons; भेजना: text / image / video / document header |
| 5 | Status | Meta से: Pending review, Approved, Rejected, Paused, Disabled, In appeal |
| 6 | Create / manage | `templates.manage` permission (Owner, Admin, Manager) — sync, create, delete |
| 7 | Preview | create form में (examples के साथ) और भेजने से पहले (भरी हुई values) |
| 8 | Rejected reason | Meta का code + आसान English मतलब (list + details) |

## API
| Method | Path | Permission |
|---|---|---|
| GET | `/api/v1/whatsapp/templates?status=&category=&search=` | templates.view |
| POST | `/api/v1/whatsapp/templates/sync` | templates.manage |
| POST | `/api/v1/whatsapp/templates` | templates.manage |
| DELETE | `/api/v1/whatsapp/templates/{ulid}` | templates.manage |
| GET | `/api/v1/whatsapp/templates/sendable?number={id}` | inbox.reply |
| POST | `/api/v1/whatsapp/conversations/{ulid}/template` | inbox.reply |
| POST | `/api/v1/whatsapp/conversations` (नई chat) | inbox.reply + contact देखने की permission |

## Meta rules जो भेजने से पहले जाँचे जाते हैं (create)
- Name: lowercase, numbers, `_`। Category: Utility / Marketing (Authentication app के login flow से)।
- Header text ≤ 60, एक ही variable `{{1}}`। Body ≤ 1,024, variables क्रम से बिना gap, शुरू / अंत में नहीं।
- हर variable का example ज़रूरी। Footer ≤ 60, variable नहीं।
- Buttons ≤ 10, website ≤ 2, phone ≤ 1, text ≤ 25; URL variable सिर्फ़ अंत में।
- Meta की error (जैसे duplicate name) साफ़ दिखती है — कोई fake success नहीं।

## भेजने के नियम
- सिर्फ़ APPROVED; pending / rejected / paused → 422।
- Template **24-घंटे window बंद हो तब भी** जा सकता है; opt-out, disconnected number, account error, platform not configured → नहीं।
- Variables: खाली नहीं, newline / tab / 4+ spaces नहीं (Meta नियम)।
- Media header: file type उसी हिसाब से (image / video / document) और size limits (Step 25)।
- नई chat: contact + business number (default पहले) → template। "Assigned only" agent की नई chat उसी को assign।
- Status flow Step 25 जैसा: Sending… → Accepted → ✓ → ✓✓ → नीले ✓✓ (Meta webhooks)।

## अभी नहीं
- Authentication (OTP), carousel, catalog / flow buttons, limited-time offer — दिखते हैं पर inbox से भेजे नहीं जाते (कारण दिखता है)।
- Media header वाले templates बनाना — WhatsApp Manager में बनाओ, फिर Sync।
- Campaigns / broadcast — अलग step।
