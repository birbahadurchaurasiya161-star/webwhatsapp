# Step 9 — Login, Logout और Tenant सुरक्षा (Hindi Guide)

इस step में users login / logout कर सकते हैं, pages और APIs सुरक्षित हैं,
और **एक business (tenant) दूसरे business का data या account कभी नहीं देख सकता**।

---

## 1. Login कैसे काम करता है

```
React /login  (email + password + Remember me)
   │ (1) GET  /sanctum/csrf-cookie            → XSRF-TOKEN cookie
   │ (2) POST /api/v1/auth/login
   ▼
Laravel
   ├─ बहुत ज़्यादा कोशिशें? (email+IP से 5 गलत → 60 सेकंड lock → 429)
   ├─ email + password सही? (password का bcrypt hash मिलाया जाता है)
   │     गलत → "These credentials do not match our records." (हमेशा यही — कौन-सा email है, यह नहीं बताते)
   ├─ account disabled? → 403
   ├─ कोई active workspace है? (membership active + tenant suspended नहीं) → नहीं तो 403
   ├─ नई session id (session fixation से बचाव)
   ├─ Remember me ✔ → 30 दिन वाली remember cookie
   ├─ last_login_at / last_login_ip + audit log "user.login"
   ▼
React → जिस page से आए थे वहीं वापस (नहीं तो /dashboard)
```

---

## 2. Database — कोई बदलाव नहीं

Login के लिए ज़रूरी सारे columns Step 7 में पहले से बने थे:
`users.status`, `users.remember_token`, `users.last_login_at`, `users.last_login_ip`, `tenant_users.status`, `tenants.status`।
कोई नई table या column नहीं जोड़ा।

---

## 3. Backend files (Laravel)

| File | काम |
|---|---|
| `app/Http/Requests/Auth/LoginRequest.php` | Validation + password जाँच + brute-force lock (5 कोशिशें / 60 सेकंड) |
| `app/Http/Controllers/Api/V1/Auth/LoginController.php` | Login: status / workspace जाँच, session regenerate, audit log |
| `app/Http/Controllers/Api/V1/Auth/SessionController.php` | `me`, `logout`, `logout-other-devices` |
| `app/Support/Tenancy/TenantResolver.php` | **Tenant सुरक्षा का दिल** — user किन workspaces में जा सकता है |
| `app/Http/Middleware/SetCurrentTenant.php` | `tenant` middleware — हर request पर current workspace set + जाँच |
| `app/Http/Controllers/Api/V1/WorkspaceController.php` | Current workspace + members, workspaces list, switch |
| `app/Http/Resources/AuthSession.php` | `{ user, tenant, role }` — login/me/switch का एक जैसा response |
| `bootstrap/app.php` | `tenant` alias + "route model binding से पहले tenant set" priority |
| `config/auth.php` | Remember me की अवधि (`AUTH_REMEMBER_MINUTES`, default 30 दिन) |
| `app/Providers/AppServiceProvider.php` | `login` rate limiter (एक IP से 10/मिनट) |

### API endpoints

| Method | URL | सुरक्षा | काम |
|---|---|---|---|
| POST | `/api/v1/auth/login` | throttle | Login |
| GET | `/api/v1/auth/me` | auth | कौन login है |
| POST | `/api/v1/auth/logout` | auth | इस device से logout |
| POST | `/api/v1/auth/logout-other-devices` | auth + password | बाकी सारे devices से logout |
| GET | `/api/v1/workspaces` | auth + verified | मेरे सारे workspaces |
| POST | `/api/v1/workspaces/{id}/switch` | auth + verified | दूसरे (अपने) workspace पर जाना |
| GET | `/api/v1/workspace` | auth + verified + **tenant** | Current workspace + members |

### Protected API routes — 3 परतें

| Middleware | न हो तो |
|---|---|
| `auth:sanctum` — login ज़रूरी | **401** Unauthenticated |
| `verified` — email verified ज़रूरी | **403** Your email address is not verified |
| `tenant` — active workspace ज़रूरी, queries उसी तक सीमित | **403** |

आगे Contacts, Inbox, Campaigns जैसे सारे routes `tenant` group के अंदर ही बनेंगे।

---

## 4. एक tenant दूसरे tenant को कैसे नहीं देख सकता

1. **TenantResolver** — user किसी workspace में तभी जा सकता है जब `tenant_users` में उसकी membership
   **active** हो और tenant **suspended/canceled न हो**। यह जाँच **हर request** पर होती है।
2. **current_tenant_id पर भरोसा नहीं** — यह सिर्फ़ "पसंद" है। अगर यह किसी ऐसे tenant पर है जिसका user member
   नहीं, तो अपने-आप user के असली workspace पर लौट आता है।
3. **TenantScope** — `tenant` middleware `CurrentTenant` set करता है, फिर हर model query में अपने-आप
   `WHERE tenant_id = ?` जुड़ जाता है।
4. **दूसरे tenant की ID डालने पर 404** — middleware route model binding से *पहले* चलता है, इसलिए
   `/contacts/{दूसरे-tenant-का-id}` पर record मिलता ही नहीं। 403 की जगह 404, ताकि यह भी पता न चले कि वो record मौजूद है।
5. **Switch सिर्फ़ अपने workspace में** — किसी और का workspace ID → 404।
6. **तुरंत असर** — membership हटते ही, tenant suspend होते ही, या user disable होते ही अगली request से access बंद।

---

## 5. Session management

| Feature | कैसे |
|---|---|
| Session cookie | HttpOnly — JavaScript नहीं पढ़ सकता (XSS से सुरक्षा) |
| CSRF | हर POST के साथ `X-XSRF-TOKEN`; token पुराना हो (419) तो React अपने-आप नया लेकर दोबारा भेजता है |
| Idle timeout | `SESSION_LIFETIME=120` — 2 घंटे कुछ न करने पर session ख़त्म |
| Remember me | 30 दिन की remember cookie (`AUTH_REMEMBER_MINUTES=43200`); session ख़त्म होने पर भी login बना रहता है |
| Logout | Session invalidate + remember cookie हटती है + `remember_token` बदलता है (पुरानी cookie बेकार) |
| Logout other devices | Password hash फिर से बनता है → बाकी devices की session / remember cookie अमान्य |
| Session expire होने पर React | कोई भी API 401 दे → user हटता है → `/login` पर "Your session has expired" |
| Tab पर लौटना | React `/auth/me` से जाँचता है — दूसरे tab में logout हुआ हो तो यहाँ भी |

---

## 6. Frontend files (React)

| File | काम |
|---|---|
| `src/pages/auth/LoginPage.tsx` | `/login` — email, password (show/hide), Remember me, error messages |
| `src/components/auth/RouteGuards.tsx` | `ProtectedRoute` (login + verified ज़रूरी) और `GuestRoute` (login हो तो dashboard) |
| `src/pages/DashboardPage.tsx` | `/dashboard` (protected) — workspace, team members, sessions |
| `src/context/AuthProvider.tsx` | login / logout / session expire / tab-focus check |
| `src/lib/api.ts` | 401 interceptor (session ख़त्म) + 419 पर CSRF retry |
| `src/services/authService.ts` | `login`, `logoutOtherDevices`, `workspace` API calls |
| `src/components/layout/Header.tsx` | "Log in" / "Start free trial" या "Dashboard" + नाम + "Log out" |

### Login error messages

| स्थिति | User को दिखता है |
|---|---|
| खाली / गलत email format | Field के नीचे: "Please enter a valid email address." |
| गलत email या password | "These credentials do not match our records." |
| 5 बार गलत | "Too many login attempts. Please try again in 58 seconds." |
| Account disabled | "Your account has been disabled. Please contact support." |
| Workspace suspended | "Your workspace is not active. Please contact support." |
| Backend बंद | "Cannot reach the API server. Is the Laravel backend running?" |
| Session ख़त्म | "Your session has expired. Please log in again." |

> React routes की सुरक्षा सिर्फ़ UI के लिए है (गलत page न दिखे)। **असली सुरक्षा API पर है** —
> कोई browser का code बदल भी दे, तो भी API बिना login/workspace के data नहीं देगी।

---

## 7. Test कैसे करें

### Automatic tests (31 नए, कुल 86)

```powershell
cd C:\laragon\www\webwhatsapp\backend
php artisan test --filter="LoginTest|TenantAccessTest"
```

- **LoginTest (20):** सही login, email case, गलत password / अनजान email पर एक ही message, validation,
  5 कोशिशों के बाद lock और 61 सेकंड बाद खुलना, remember cookie (सिर्फ़ ✔ पर, 30 दिन, HttpOnly),
  disabled user, suspended workspace, दूसरे workspace पर shift, deleted user, logout + token rotate,
  guest के लिए 6 protected routes पर 401, unverified पर 403, logout other devices, पुराना password hash → session ख़त्म।
- **TenantAccessTest (11):** सिर्फ़ अपने members, सिर्फ़ अपने workspaces, दूसरे tenant में switch → 404,
  अपने दूसरे workspace में switch, invited membership से switch नहीं, हर query अपने tenant तक,
  दूसरे tenant का record ID → 404, गलत current_tenant_id, membership हटते ही 403, tenant suspend → 403,
  disabled user तुरंत logout।

### Browser में

1. http://localhost:5173/dashboard → अपने-आप `/login`
2. गलत password → लाल error; सही password + Remember me → `/dashboard`
3. Header में "Log out" → `/login`; फिर `/dashboard` खोलें → वापस `/login`
