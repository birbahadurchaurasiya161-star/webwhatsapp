# Step 8 — User Registration System (Hindi Guide)

इस step में नया business हमारे SaaS पर **sign up** कर सकता है।
एक form भरते ही उसका पूरा workspace अपने-आप तैयार हो जाता है।

---

## 1. पूरा flow एक नज़र में

```
React /register form
   │  (1) GET  /sanctum/csrf-cookie        → XSRF-TOKEN cookie (CSRF सुरक्षा)
   │  (2) POST /api/v1/auth/register        → validation → एक DB transaction
   ▼
Laravel
   ├─ user बना (password bcrypt hash)
   ├─ tenant बना (= business का workspace)
   ├─ owner को tenant से जोड़ा (tenant_users, role = owner)
   ├─ default workspace: current_tenant_id, 14-दिन trial, "General" team, owner की agent profile
   ├─ 3 default lead sources (Tenant model अपने-आप बनाता है)
   ├─ audit log: tenant.registered
   ├─ session login (Sanctum) — user तुरंत logged-in
   └─ verification email (transaction सफल होने के बाद)
   ▼
React /verify-email/notice  ("Check your email" + Resend button)
   ▼
Email का link → React /verify-email/{user}/{hash}?expires=…&signature=…
   │  (3) GET /api/v1/auth/email/verify/{user}/{hash}?expires=…&signature=…
   ▼
email_verified_at भरा गया + audit log: user.email_verified → "Email verified!"
```

---

## 2. Database architecture — कोई बदलाव नहीं

Step 7 में बनी 23 tables **वैसी ही** हैं। कोई नई table या column नहीं जोड़ा।

**"Default workspace" का मतलब क्या है?**
हमारे design में **tenant = workspace** है (एक business = एक tenant)।
इसलिए अलग `workspaces` table की ज़रूरत नहीं। "Default workspace बनाना" यानी:

| काम | कहाँ save होता है |
|---|---|
| user का चुना हुआ workspace | `users.current_tenant_id` |
| free trial (default plan: growth, 14 दिन) | `subscriptions` (status = trialing) |
| पहली team "General" | `teams` |
| owner की agent profile (chats assign हो सकें) | `agents` + `agent_team` |
| default lead sources (WhatsApp, Website, Manual) | `lead_sources` |

---

## 3. Backend files (Laravel)

| File | काम |
|---|---|
| `app/Http/Requests/Auth/RegisterRequest.php` | Form validation + data साफ़ करना (email lowercase, phone से space/dash हटाना) |
| `app/Actions/Auth/RegisterBusiness.php` | असली काम — सब कुछ **एक transaction** में (कोई step fail = कुछ save नहीं) |
| `app/Http/Controllers/Api/V1/Auth/RegisterController.php` | Request → Action → login → 201 response |
| `app/Http/Controllers/Api/V1/Auth/EmailVerificationController.php` | Link verify करना + link दोबारा भेजना |
| `app/Http/Controllers/Api/V1/Auth/SessionController.php` | `/auth/me` (कौन login है) और `/auth/logout` |
| `app/Http/Resources/UserResource.php`, `TenantResource.php` | Response में क्या जाए — password/numeric id कभी नहीं |
| `app/Providers/AppServiceProvider.php` | Password नियम, verification email का design/link, rate limits |
| `config/saas.php` | Frontend URL, default plan, trial दिन, link expiry, default team नाम |
| `bootstrap/app.php` | `statefulApi()` — React को Sanctum session cookie मिलती है |

### API endpoints

| Method | URL | Login चाहिए? | काम |
|---|---|---|---|
| POST | `/api/v1/auth/register` | नहीं (एक IP से 5/मिनट) | नया business |
| GET | `/api/v1/auth/email/verify/{user}/{hash}` | नहीं (signed link) | Email verify |
| POST | `/api/v1/auth/email/verification-notification` | हाँ (6/मिनट) | Link दोबारा भेजें |
| GET | `/api/v1/auth/me` | हाँ | User + workspace + role |
| POST | `/api/v1/auth/logout` | हाँ | Logout |

### Validation नियम

| Field | नियम |
|---|---|
| Name | ज़रूरी, 2–100 अक्षर |
| Business Name | ज़रूरी, 2–150 अक्षर |
| Email | सही format, पहले से registered नहीं (बड़े/छोटे अक्षर का फ़र्क नहीं) |
| Mobile | Country code के साथ E.164 format — जैसे `+919876543210` (WhatsApp यही format इस्तेमाल करता है) |
| Password | कम से कम 8, ज़्यादा से ज़्यादा 72 अक्षर; बड़े + छोटे अक्षर + number; production में "leaked password" जाँच भी |
| Confirm Password | Password से मेल खाना चाहिए |

---

## 4. Security — क्या-क्या सुरक्षित किया

1. **Password hashing** — `User` model का `hashed` cast password को **bcrypt** से hash करता है।
   Database में `$2y$12$…` दिखता है, असली password कहीं नहीं (न log में, न response में)।
2. **CSRF सुरक्षा** — React पहले `/sanctum/csrf-cookie` बुलाता है; हर POST के साथ `X-XSRF-TOKEN` header जाता है।
3. **Session cookie (HttpOnly)** — JavaScript token को पढ़ नहीं सकता, इसलिए XSS से token चोरी का ख़तरा कम।
   Login के बाद session id बदल दी जाती है (session fixation से बचाव)।
4. **Signed verification link** — link में `expires` (60 मिनट) और `signature` है। URL का एक अक्षर भी बदला → 403।
   Link में database की numeric id नहीं, **ULID** है (कितने users हैं, यह अंदाज़ा नहीं लगता)।
5. **Rate limiting** — register: 5/मिनट प्रति IP; resend email: 6/मिनट।
6. **Mass assignment सुरक्षा** — `is_super_admin`, `current_tenant_id` form से नहीं भरे जा सकते।
7. **Transaction** — आधा-अधूरा account कभी नहीं बनता। Email transaction के *बाद* जाता है, और mail server ख़राब हो तो भी registration fail नहीं होता (user "Resend" दबा सकता है)।

---

## 5. Frontend files (React)

| File | काम |
|---|---|
| `src/lib/api.ts` | `withXSRFToken`, `ensureCsrfCookie()`, `getValidationErrors()` |
| `src/lib/validation.ts` | Browser में वही नियम जो server पर हैं + password strength |
| `src/services/authService.ts` | register / me / logout / resend / verify API calls |
| `src/context/AuthProvider.tsx`, `src/hooks/useAuth.ts` | पूरे app को पता कि कौन login है |
| `src/layouts/AuthLayout.tsx` | Sign up pages का split design (बाएँ form, दाएँ brand panel) |
| `src/pages/auth/RegisterPage.tsx` | `/register` form — show/hide password, strength meter, country code |
| `src/pages/auth/CheckEmailPage.tsx` | `/verify-email/notice` — "Check your email" + Resend |
| `src/pages/auth/VerifyEmailPage.tsx` | `/verify-email/:user/:hash` — link verify |
| `src/components/layout/Header.tsx` | Login नहीं → "Start free trial"; login है → नाम + business + Log out |

> Browser वाली validation सिर्फ़ सुविधा के लिए है (तुरंत error)। असली सुरक्षा हमेशा server पर है।

---

## 6. `.env` settings (backend)

```env
MAIL_MAILER=smtp
MAIL_HOST=127.0.0.1
MAIL_PORT=1025                          # Laragon Mailpit (local test inbox)
MAIL_FROM_ADDRESS="noreply@webwhatsapp.test"
SANCTUM_STATEFUL_DOMAINS=localhost:5173,127.0.0.1:5173
SAAS_DEFAULT_PLAN=growth
```

Production में `MAIL_*` की जगह असली email service (जैसे Amazon SES, Brevo) की settings आएँगी —
वो password कभी Git में नहीं जाएगा (सिर्फ़ server की `.env` में)।

---

## 7. खुद test कैसे करें

### Automatic tests (20 नए, कुल 55)

```powershell
cd C:\laragon\www\webwhatsapp\backend
php artisan test --filter=Registration
```

ये tests जाँचते हैं: सारे records बने, password hashed, verification email गया, गलत input पर 422,
duplicate email, unique slug, rollback, signed link (सही/बदला हुआ/expired), resend, me/logout, rate limit।

### Browser में

1. Laragon → **Start All** (MySQL, Redis, Mailpit)
2. Backend: `php artisan serve` · Frontend: `npm run dev`
3. http://localhost:5173/register खोलें → form भरें → **Create account**
4. Email देखें: **http://localhost:8025** (Mailpit) → "Verify email address" दबाएँ
5. "Email verified!" दिखेगा; header में आपका नाम + business दिखेगा

### Database में देखें

```sql
SELECT id, email, phone, LEFT(password,7), email_verified_at, current_tenant_id FROM users ORDER BY id DESC LIMIT 1;
SELECT id, name, slug, status, trial_ends_at FROM tenants ORDER BY id DESC LIMIT 1;
SELECT * FROM tenant_users ORDER BY id DESC LIMIT 1;
SELECT * FROM subscriptions ORDER BY id DESC LIMIT 1;
SELECT event FROM audit_logs ORDER BY id DESC LIMIT 2;
```

---

## 8. अभी क्या नहीं बनाया (अगले steps)

- Login page और "Forgot password" (अभी sign up के बाद अपने-आप login होता है)
- Dashboard और "email verified होना ज़रूरी" वाली route सुरक्षा
- Team members को invite करना
