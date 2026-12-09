# Customer Dashboard (Step 13, analytics: Step 30)

Business users (owner, admin, manager, agent) login के बाद `/dashboard` पर पहुँचते हैं। बाएँ sidebar है और बीच में widgets। हर नंबर Laravel API (`GET /api/v1/dashboard`) से **उसी business का असली data** है; कोई hardcoded/fake data नहीं।

---

## Layout

- **Sidebar** (`frontend/src/layouts/DashboardLayout.tsx`): Dashboard, WhatsApp Inbox, Contacts, Leads | Engage: Campaigns, Automation, Templates, Reports | Workspace: Integrations, Team, Billing, Settings
- Mobile/tablet पर sidebar की जगह ☰ menu (drawer) आता है।
- ऊपर business का नाम + आपका role, और दाएँ user menu (Settings, Log out)।
- Trial चल रहा हो तो sidebar में "Free trial · Ends on …" दिखता है।

| Page | हालत |
|------|------|
| Dashboard | ✅ पूरा (इस step में) |
| Team | ✅ members list (`GET /api/v1/workspace`) |
| Settings | ✅ workspace info + "log out other devices" |
| Inbox, Contacts, Leads, Campaigns, Automation, Templates, Reports, Integrations, Billing | "Coming soon" page। अगले steps में बनेंगे; कोई नकली data नहीं दिखाया गया |

---

## Widgets और उनका हिसाब

| Widget | कैसे गिना जाता है | Permission |
|--------|-------------------|------------|
| **Total leads** | सारे leads (all time) + कितने pipeline में खुले हैं | `leads.view` |
| **New leads** | चुनी अवधि में बने leads | `leads.view` |
| **WhatsApp conversations** | चुनी अवधि में शुरू हुई chats + अभी open + unassigned | `inbox.view_all` (सब) / `inbox.view_assigned` (agent को सिर्फ़ अपनी) |
| **Converted leads** | चुनी अवधि में **won** हुए leads + conversion % + won value | `leads.view` |
| **Total contacts** (Step 30) | जो contacts user को दिखते हैं (`contacts.view_all` नहीं → सिर्फ़ अपने) + इस अवधि में नए + opted in | `contacts.view` |
| **Pending follow-ups** (Step 30) | अभी खुले: open leads जिन पर follow-up date है + open tasks; कितने overdue। `leads.view_all` वाले → पूरी team, बाकी → सिर्फ़ अपने | `leads.view` / `tasks.view` |
| **WhatsApp messages sent / received** (Step 30) | चुनी अवधि के outbound / inbound messages; delivery % और failed | conversations जैसा (agent → सिर्फ़ अपनी chats) |
| **Leads over time** | Bar chart: हर दिन new + converted (62 दिन से लंबी range में हर हफ़्ता) | `leads.view` |
| **Lead sources** | Bar chart: चुनी अवधि के leads का source-wise count और % | `leads.view` |
| **WhatsApp messages** (Step 30) | Line chart: हर दिन sent + received | inbox |
| **Delivery report** (Step 30) | Accepted by WhatsApp → Delivered → Read, Failed, Waiting to send; template / campaign messages की गिनती | inbox |
| **Recent activity** (Step 30) | इस अवधि की 15 सबसे नई lead + contact activities, सिर्फ़ उन records की जो user को दिखते हैं | `leads.view` / `contacts.view` |
| **Agent performance** | हर agent: chats मिलीं, resolve कीं, पहला जवाब औसतन कितनी देर में, leads, won | `reports.view` (owner/admin/manager) |

- हर card पर **पिछली उतनी ही लंबी अवधि से तुलना** दिखती है (+12% हरा / −8% लाल)। पिछली अवधि 0 हो तो "New this period" दिखता है।
- Permission न हो तो API उस widget को `null` भेजता है, और UI में "No access" दिखता है। Agent को agent performance नहीं दिखता (test से साबित)।
- **Conversion %** = इस अवधि में बने leads में से कितने won हुए।

### WhatsApp message statistics (Step 30)

- हर संख्या `messages` table के असली `status` से है, जिसे Meta के delivery webhooks भरते हैं; कोई अनुमान नहीं।
- **Accepted by WhatsApp** = sent + delivered + read। **Delivered** = delivered + read। **Delivery %** = delivered ÷ accepted, **Read %** = read ÷ delivered।
- "Messages sent" card में failed और waiting वाले भी गिने जाते हैं (जितने भेजने की कोशिश हुई)।
- Chart: SQL में UTC के 60-मिनट टुकड़ों में गिनती (IST जैसे आधे घंटे वाले timezone में 15 मिनट), फिर business के timezone के दिन में जोड़ा जाता है। लाखों messages PHP memory में नहीं आते, और रात 12 बजे के पास वाले messages भी सही दिन में गिने जाते हैं।

### Charts (Step 30)

- Library: **Recharts 3** (`frontend/src/components/dashboard/DashboardCharts.tsx`)। Dashboard इसे lazy-load करता है: chart code अलग chunk में आता है, पहला page load भारी नहीं होता।
- रंग: blue `#2563eb` (New / Received) और brand green `#059669` (Converted / Sent)। Colorblind separation और white background पर contrast, दोनों palette validator से pass हैं।
- हर chart में hover tooltip और legend है; legend series के तय क्रम में दिखता है।

### Lead "won" होने का समय
Lead का status **won** करते ही `won_at` अपने-आप भर जाता है (`Lead` model)। Won से हटाने पर यह साफ़ हो जाता है; **lost** के लिए `lost_at` भी इसी तरह भरता है। "Converted leads" इसी तारीख से गिना जाता है।

> यह इस step में मिला एक bug था: पहले `won_at` कोई भरता ही नहीं था, तो converted हमेशा 0 आता।

---

## Date filter

- Options: Today, Last 7 days, Last 30 days (default), Last 90 days, This month, और Custom range।
- Filter URL में रहता है (`/dashboard?range=7d` या `?from=2026-11-01&to=2026-11-30`), इसलिए refresh करने या link share करने पर वही अवधि खुलती है।
- **"आज" business के timezone में गिना जाता है** (`tenants.timezone`, जैसे Asia/Kolkata), browser के timezone में नहीं। इससे अलग शहरों में बैठी team को एक जैसे नंबर दिखते हैं।
- Server पर नियम: तारीख का format `YYYY-MM-DD` हो, `to` ≥ `from` हो, और range ज़्यादा से ज़्यादा 366 दिन हो (गलत होने पर 422)।

---

## Loading / Empty / Error states

| हालत | क्या दिखता है |
|------|--------------|
| पहली बार load | Skeleton cards (असली layout जैसे, ताकि page उछले नहीं) |
| Filter बदला | पुराने नंबर हल्के (fade) दिखते हैं जब तक नए न आ जाएँ |
| बिल्कुल नया business (0 leads) | "Your dashboard is ready" + Connect WhatsApp button; सारे cards 0 |
| अवधि में कोई lead नहीं | Chart/sources में "No leads in this period" |
| कोई agent नहीं | "No agents yet …" |
| Permission नहीं | "No access" / "visible to owners, admins and managers" |
| API error / server बंद | Error message + "Try again" button |

---

## सुरक्षा

- Route `tenant` middleware के अंदर है: login + verified email + workspace की membership ज़रूरी (Step 11)।
- हर query `TenantScope` से सिर्फ़ उसी business की। Business A को Business B के leads/chats/agents कभी नहीं दिखते, `?tenant_id=` भेजने पर भी नहीं (test)।
- Rate limit: 60 requests/मिनट।

---

## Files

**Backend**
- `app/Http/Controllers/Api/V1/Tenant/DashboardController.php`: सारे widgets
- `app/Http/Requests/Tenant/DashboardRequest.php`: date validation + business timezone
- `app/Models/Lead.php`: won_at / lost_at अपने-आप
- `routes/api.php`: `GET /api/v1/dashboard`
- `tests/Feature/Tenancy/CustomerDashboardTest.php`: 17 tests (Step 30: contacts, message stats, pending follow-ups, recent activity — हर एक में tenant isolation और agent scope)
- `database/migrations/2026_12_21_100001_add_dashboard_index_to_messages_table.php` (Step 30)

**Frontend**
- `layouts/DashboardLayout.tsx`: sidebar + topbar
- `pages/app/DashboardPage.tsx`: widgets, agent table, delivery report, date filter, states
- `components/dashboard/DashboardCharts.tsx` (Recharts), `RecentActivities.tsx` (Step 30)
- `pages/app/TeamPage.tsx`, `SettingsPage.tsx`, `ComingSoonPage.tsx`
- `lib/dateRange.ts`: business timezone वाले date presets
- `components/ui/panel.tsx`, `lib/uiStyles.ts`: admin और customer panel के साझा UI pieces (पहले `components/admin/ui.tsx` में थे)

Step 13 में database में **कोई बदलाव नहीं** हुआ था; ज़रूरी columns (`lead_sources.type`, `leads.won_at`, `conversations.first_response_at`, `resolved_at`, `agents`) Step 6 से मौजूद थे।

Step 30 में सिर्फ़ एक **index** जुड़ा: `messages (tenant_id, direction, created_at)`। `messages` सबसे तेज़ बढ़ने वाली table है, और बिना इस index के हर dashboard load उस business के सारे messages पढ़ता। कोई column या data नहीं बदला।

```powershell
cd backend
php artisan test --filter=CustomerDashboardTest
php artisan test
```

पूरी suite: **409/409 pass** (Step 30)।
