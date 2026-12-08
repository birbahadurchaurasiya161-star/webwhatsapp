# Step 4 — React Frontend Setup

> React + TypeScript + Vite + Tailwind CSS + React Router + Axios
> Basic layout, homepage, status page और Laravel health-check API से connection।
> पूरा dashboard अभी **नहीं**।

---

## Folder Structure

```
C:\laragon\www\webwhatsapp\
├── backend\        ← Laravel API   → http://localhost:8000
├── frontend\       ← React app     → http://localhost:5173   (यह step)
└── docs\
```

```
frontend\
├── .env                     ← API का पता (Git में नहीं जाता)
├── .env.example             ← नमूना (Git में जाता है)
├── index.html               ← page title, favicon
├── vite.config.ts           ← Vite + Tailwind plugin + "@" alias + port 5173
├── public\favicon.svg
└── src\
    ├── main.tsx             ← app की शुरुआत: Router को चालू करता है
    ├── router.tsx           ← सारे URLs (routes)
    ├── index.css            ← Tailwind + brand रंग (design tokens)
    ├── vite-env.d.ts        ← .env variables के TypeScript types
    ├── lib\
    │   ├── config.ts        ← .env settings एक जगह
    │   └── api.ts           ← Axios client + error messages
    ├── types\api.ts         ← API responses के TypeScript types
    ├── services\healthService.ts  ← /health API call
    ├── hooks\useHealth.ts   ← health data + loading/error state वाला React hook
    ├── layouts\AppLayout.tsx      ← Header + Page + Footer
    ├── components\
    │   ├── icons.tsx
    │   ├── SystemStatusCard.tsx   ← backend status card
    │   └── layout\ (Header, Footer, Logo)
    └── pages\
        ├── HomePage.tsx     ← "/"
        ├── StatusPage.tsx   ← "/status"
        └── NotFoundPage.tsx ← कोई भी गलत URL (404)
```

> **Layers का नियम (backend जैसा ही):**
> Page/Component → Hook → Service → Axios client (`lib/api.ts`) → Laravel API।
> Component कभी सीधे Axios नहीं बुलाता — इससे code साफ़ और बदलने में आसान रहता है।

---

## 1. Frontend folder बनाना

```powershell
cd C:\laragon\www\webwhatsapp
```
```powershell
npm create vite@latest frontend -- --template react-ts --no-interactive
```
- `react-ts` = React + TypeScript template
- Vite = बहुत तेज़ dev server और build tool

बाद में Vite के demo files (`App.tsx`, `App.css`, `assets/`) हटा दिए गए।

---

## 2. Dependencies install करना

```powershell
cd frontend
```
```powershell
npm install
```
```powershell
npm install react-router axios
```
```powershell
npm install -D tailwindcss @tailwindcss/vite
```

| Package | Version | काम |
|---|---|---|
| react, react-dom | 19 | UI library |
| typescript | 7 | Types — गलतियाँ code चलाने से पहले पकड़ना |
| vite | 8 | Dev server + production build |
| react-router | 8 | Pages / URLs |
| axios | 1.22 | Backend API calls |
| tailwindcss + @tailwindcss/vite | 4 | Styling (CSS classes) |
| oxlint | — | Code की गलतियाँ जाँचने वाला linter (Vite के साथ आया) |

---

## 3. Tailwind CSS Configure

Tailwind v4 में अलग `tailwind.config.js` की ज़रूरत नहीं। सिर्फ़ दो काम:

**(a)** `frontend/vite.config.ts` में plugin:
```ts
import tailwindcss from '@tailwindcss/vite'
plugins: [react(), tailwindcss()],
```

**(b)** `frontend/src/index.css` में:
```css
@import 'tailwindcss';

@theme {
  --color-brand-600: #059669;   /* WhatsApp जैसा हरा */
  ...
}
```
अब पूरे app में `bg-brand-600`, `text-brand-700` जैसी classes चलती हैं। **Brand रंग बदलना हो तो सिर्फ़ `index.css` बदलें।**

**Bonus — "@" alias:** `@/components/...` लिखने पर `src/components/...` मिलता है (`vite.config.ts` + `tsconfig.app.json` में सेट)। TypeScript का `strict` mode भी चालू किया।

---

## 4. React Router Configure

**File:** `frontend/src/router.tsx`

| URL | Page |
|---|---|
| `/` | HomePage |
| `/status` | StatusPage (हर 30 सेकंड auto-refresh) |
| `/कुछ-भी-गलत` | NotFoundPage (404) |

सारे pages `AppLayout` के अंदर हैं, इसलिए Header और Footer हर page पर अपने-आप आते हैं।
`main.tsx` में `<RouterProvider router={router} />` से router चालू होता है।

> नया page जोड़ना हो: `pages/` में component बनाएँ → `router.tsx` में एक line जोड़ें।

---

## 5. Basic Application Layout

**File:** `frontend/src/layouts/AppLayout.tsx`

```
┌────────────────────────────────────────┐
│ Header: Logo · Home · Features · Status │  ← ऊपर चिपका रहता है (sticky)
├────────────────────────────────────────┤
│            <Outlet />  (page)           │
├────────────────────────────────────────┤
│ Footer                                  │
└────────────────────────────────────────┘
```
- Mobile पर Header में ☰ menu button आता है
- `/#features` link उसी section तक smooth scroll करता है

---

## 6. Homepage

**File:** `frontend/src/pages/HomePage.tsx`

1. **Hero** — headline, 2 buttons, highlights, और दाईं ओर WhatsApp-style chat mockup
2. **Features** — 6 cards (Team Inbox, Broadcast, Chatbot, CRM, Templates, Analytics)
3. **Platform status** — live backend connection card

Design: सफ़ेद background, slate text, emerald (हरा) brand रंग, rounded cards, हल्की shadows — clean SaaS look; mobile पर भी ठीक।

---

## 7. React ↔ Laravel Connection

### (a) API का पता — `frontend/.env`
```env
VITE_API_URL=http://localhost:8000/api/v1
VITE_APP_NAME=WebWhatsApp
```
> ⚠️ `VITE_` वाली हर value browser में दिखती है — यहाँ कभी password/secret न रखें।

### (b) Axios client — `frontend/src/lib/api.ts`
- `baseURL` = `.env` वाला API पता
- `Accept: application/json` header
- `withCredentials: true` — आगे login (Sanctum cookies) के लिए
- `getErrorMessage()` — हर error को आसान message में बदलना (जैसे "Cannot reach the API server")

### (c) Flow
```
SystemStatusCard → useHealth() → fetchHealth() → api.get('/health') → Laravel
```
Backend 503 (degraded) लौटाए तो भी data दिखता है — कौन-सा check fail हुआ।

### (d) Laravel में CORS — `backend/config/cors.php`
Browser सुरक्षा के लिए दूसरे port/domain से API call तभी होने देता है जब backend इजाज़त दे।
```php
'allowed_origins' => explode(',', env('FRONTEND_URL', 'http://localhost:5173')),
'supports_credentials' => true,
```
- सिर्फ़ हमारा frontend (`FRONTEND_URL` backend `.env` में) allowed — कोई और website नहीं
- Production में `FRONTEND_URL=https://app.yourdomain.com` कर देंगे
- Test: `backend/tests/Feature/Api/V1/CorsTest.php`

---

## 8. चलाना और Test करना

### दो terminal खोलें

**Terminal 1 — Backend:**
```powershell
cd C:\laragon\www\webwhatsapp\backend
```
```powershell
php artisan serve
```

**Terminal 2 — Frontend:**
```powershell
cd C:\laragon\www\webwhatsapp\frontend
```
```powershell
npm run dev
```

Browser में खोलें: **http://localhost:5173**

### जाँच के नतीजे (8 Dec 2026 को चलाकर देखा)

| Test | नतीजा |
|---|---|
| Homepage खुला, status card | ✅ "All systems operational" — MySQL, Redis, Cache सब ✓ |
| `/status` page | ✅ वही status + हर 30s auto-refresh |
| Backend बंद किया | ✅ लाल "API unreachable" + `php artisan serve` चलाने की सलाह |
| Backend फिर चालू करके "Check again" (↻) | ✅ वापस "All systems operational" |
| `/does-not-exist` | ✅ 404 page |
| Mobile size (375px) | ✅ ☰ menu, layout ठीक |
| Browser console errors | ✅ कोई नहीं |
| `npm run build` (TypeScript check + build) | ✅ सफल |
| `npm run lint` | ✅ कोई warning नहीं |
| `php artisan test` (backend) | ✅ 8 tests passed |

### ज़रूरी Commands

| Command | काम |
|---|---|
| `npm run dev` | Development server (code बदलते ही browser अपने-आप update) |
| `npm run build` | Production build (`dist/` folder) — TypeScript गलतियाँ भी पकड़ता है |
| `npm run lint` | Code quality जाँच |
| `npm run preview` | Production build को locally देखना |

---

## Problems & Solutions

| Problem | हल |
|---|---|
| Status card: "Cannot reach the API server" | Terminal 1 में `php artisan serve` चल रहा है? |
| Console में CORS error | `backend/.env` में `FRONTEND_URL=http://localhost:5173`, फिर `php artisan config:clear` |
| `Port 5173 is already in use` | पुराना `npm run dev` बंद करें (हम जान-बूझकर दूसरा port नहीं लेते, क्योंकि CORS सिर्फ़ 5173 को allow करता है) |
| `.env` बदला पर असर नहीं | `npm run dev` बंद करके दोबारा चलाएँ |
| Redis fail | Laragon → Start All |
