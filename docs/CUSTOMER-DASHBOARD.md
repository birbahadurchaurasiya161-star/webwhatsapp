# Customer Dashboard (Step 13)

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
| **Facebook / Instagram / Website / WhatsApp leads** | चुनी अवधि में बने leads, lead source के type से (`facebook_ads`, `instagram`, `website`, `whatsapp`) | `leads.view` |
| **Leads over time** | हर दिन new + converted (62 दिन से लंबी range में हर हफ़्ता) | `leads.view` |
| **Lead sources** | चुनी अवधि के leads का source-wise हिस्सा | `leads.view` |
| **Agent performance** | हर agent: chats मिलीं, resolve कीं, पहला जवाब औसतन कितनी देर में, leads, won | `reports.view` (owner/admin/manager) |

- हर card पर **पिछली उतनी ही लंबी अवधि से तुलना** दिखती है (+12% हरा / −8% लाल)। पिछली अवधि 0 हो तो "New this period" दिखता है।
- Permission न हो तो API उस widget को `null` भेजता है, और UI में "No access" दिखता है। Agent को agent performance नहीं दिखता (test से साबित)।
- **Conversion %** = इस अवधि में बने leads में से कितने won हुए।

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
- `tests/Feature/Tenancy/CustomerDashboardTest.php`: 13 tests

**Frontend**
- `layouts/DashboardLayout.tsx`: sidebar + topbar
- `pages/app/DashboardPage.tsx`: widgets, chart, agent table, date filter, states
- `pages/app/TeamPage.tsx`, `SettingsPage.tsx`, `ComingSoonPage.tsx`
- `lib/dateRange.ts`: business timezone वाले date presets
- `components/ui/panel.tsx`, `lib/uiStyles.ts`: admin और customer panel के साझा UI pieces (पहले `components/admin/ui.tsx` में थे)

Database में **कोई बदलाव नहीं**। ज़रूरी columns (`lead_sources.type`, `leads.won_at`, `conversations.first_response_at`, `resolved_at`, `agents`) Step 6 से मौजूद थे।

```powershell
cd backend
php artisan test --filter=CustomerDashboardTest
php artisan test
```

पूरी suite: **184/184 pass**।
