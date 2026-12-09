# WhatsApp Team Inbox (Step 27)

पूरी team एक ही inbox में WhatsApp chats संभालती है — assignment, status, internal notes, customer profile
और **real-time** updates (Laravel Reverb WebSocket)। हर user को सिर्फ़ उतनी chats दिखती हैं जितनी उसकी role अनुमति देती है।

```
Meta webhook → ProcessWhatsAppWebhook → message saved ─┐
Send / status / assign / note / read (API) ────────────┼─▶ InboxBroadcaster (DB commit के बाद)
                                                       │      → InboxUpdated event (queue) → Reverb
Browser (Echo + pusher-js) ◀── private channel ────────┘      payload: {type, conversation_id, message_id}
   └─ event मिलते ही API से ताज़ा data (policy फिर जाँचती है)
```

## Requirements
| # | क्या | कैसे |
|---|---|---|
| 1 | सभी conversations की list | `/inbox` — नई activity ऊपर, 30 / page |
| 2 | Contact name + number | list + header; किस business number पर आई |
| 3 | Real-time incoming | Reverb private channels; बंद हो तो हर 8 सेकंड refresh ("Auto-refresh" badge) |
| 4 | Agent assignment | header में "Assign to" (`inbox.assign`: Owner, Admin, Manager) |
| 5 | Status | Open / Pending / Closed (पुराना "resolved" = Closed); customer का नया message या हमारा reply → फिर Open |
| 6 | Internal notes | Details panel; सिर्फ़ team को, WhatsApp पर कभी नहीं जाते |
| 7 | Search + filters | नाम / phone / email; status tabs; assignee (मेरी / unassigned / किसी agent की); number; unread |
| 8 | Unread count | हर chat पर badge + "Unread" filter पर कुल chats; chat खोलते ही 0 (दूसरी screens पर भी) |
| 9 | Customer profile panel | email, company, source, opt-in, chats, reply window, leads — contact देखने की permission जितना |
| 10 | WebSocket | Laravel Reverb (official) + Laravel Echo |

## Permission के हिसाब से दिखना
| Permission | List / chat | Real-time channel |
|---|---|---|
| `inbox.view_all` | workspace की सारी chats | `inbox.{tenant}.all` |
| `inbox.view_assigned` | सिर्फ़ उसे assigned (बाकी 404) | `inbox.{tenant}.user.{user}` |
| `inbox.reply` | reply, status, notes | — |
| `inbox.assign` | assign / unassign, किसी का भी note हटाना | — |

- Channel subscribe पर (`POST /api/v1/broadcasting/auth`) server membership + permission database से जाँचता है — tenant id client से आता है पर उस पर भरोसा नहीं।
- दोबारा assign होने पर पुराने agent को भी event जाता है (उसकी list से chat हट जाती है); उसके बाद वह chat उसे 404 देती है।
- Event में message text / contact details नहीं — सिर्फ़ ids; असली data API से (policy के साथ)।
- Reverb सिर्फ़ allowed origins (`REVERB_ALLOWED_ORIGINS`) से connection लेता है; private channel बिना सही signature के नहीं मिलता।
- Profile: contact देखने की permission न हो (जैसे agent, contact किसी और का) तो सिर्फ़ नाम / नंबर / opt-in।

## API
| Method | Path |
|---|---|
| GET | `/api/v1/whatsapp/conversations?status=&assigned=me\|unassigned\|{user}&unread=1&number=&search=` |
| GET | `/api/v1/whatsapp/conversations/{id}` (messages + profile; unread reset) |
| PATCH | `/api/v1/whatsapp/conversations/{id}` `{status: open\|pending\|closed}` |
| PATCH | `/api/v1/whatsapp/conversations/{id}/assignment` `{user_id: member ulid \| null}` |
| GET / POST | `/api/v1/whatsapp/conversations/{id}/notes` |
| DELETE | `/api/v1/whatsapp/conversations/{id}/notes/{note}` |
| POST | `/api/v1/broadcasting/auth` (Echo channel auth) |

Database: नई table `conversation_notes` (notes messages नहीं हैं — WhatsApp पर नहीं जाते, author / delete नियम अलग)।
पहली बार assign होने वाले member का `agents` profile अपने आप बनता है।

## चलाना (local)
```
php artisan reverb:start          # WebSocket server (port 8080)
php artisan queue:work            # broadcasts queue से जाते हैं
```
`.env`: `BROADCAST_CONNECTION=reverb`, `REVERB_APP_ID/KEY/SECRET` (`php artisan reverb:install` बनाता है — commit नहीं),
`REVERB_HOST=127.0.0.1` (Windows पर `localhost` IPv6 पर जा सकता है), `REVERB_ALLOWED_ORIGINS=localhost,webwhatsapp.test`।
Reverb बंद हो तब भी inbox चलता है (8 सेकंड refresh) और messaging नहीं रुकती।

## Production
- Reverb को Supervisor से चलाओ; Nginx से `wss://` (TLS) proxy, `REVERB_SCHEME=https`, `REVERB_PORT=443`।
- `REVERB_ALLOWED_ORIGINS` में सिर्फ़ अपना app domain।
- Queue worker हमेशा चालू (broadcast + messaging jobs)।
