# Step 10 — Forgot Password और Reset Password (Hindi Guide)

User अपना password भूल जाए तो email पर एक सुरक्षित link आता है, उससे नया password बनता है।
सब कुछ **Laravel के अपने Password Broker** से — कोई custom token logic नहीं।

---

## 1. पूरा flow

```
/login → "Forgot password?"
   ▼
React /forgot-password  (email डालो)
   │  POST /api/v1/auth/forgot-password
   ▼
Laravel Password Broker
   ├─ user मिला + active है? → 64 अक्षर का random token बनाओ
   │     database में सिर्फ़ token का bcrypt HASH (password_reset_tokens table)
   │     email में असली token वाला link
   ├─ user नहीं मिला / disabled / 60 सेकंड में दोबारा माँगा → कोई email नहीं
   └─ जवाब हर हाल में एक जैसा: "If an account exists for this email, we have sent…"
   ▼
Email: "Reset password" बटन → http://localhost:5173/reset-password/{token}?email=…
   ▼
React /reset-password/{token}
   │  POST /api/v1/auth/reset-password/validate → link valid? नहीं तो "Link expired" screen
   │  नया password + confirm (strength meter)
   │  POST /api/v1/auth/reset-password
   ▼
Laravel
   ├─ token सही + 60 मिनट के अंदर + इसी email का? नहीं → 422 "invalid or has expired"
   ├─ नया password (bcrypt), token delete (link दोबारा नहीं चलेगा)
   ├─ remember_token बदला → पुरानी "Remember me" cookies बेकार
   ├─ password hash बदला → बाकी devices की sessions अपने-आप ख़त्म
   └─ audit log: user.password_reset
   ▼
React /login → "Your password has been reset…" (email पहले से भरा)
```

---

## 2. Database — कोई बदलाव नहीं

Laravel की default `password_reset_tokens` table (email, token-hash, created_at) पहले से मौजूद है।

---

## 3. Token कितना सुरक्षित है

| सुरक्षा | कैसे |
|---|---|
| अंदाज़ा नहीं लगा सकते | 64 अक्षर का cryptographically random token |
| Database लीक हो तो भी सुरक्षित | DB में सिर्फ़ bcrypt hash — असली token सिर्फ़ email में |
| Expiry | 60 मिनट (`AUTH_PASSWORD_RESET_EXPIRE`) |
| एक बार ही | Reset होते ही token delete |
| नया link = पुराना बेकार | एक email का एक ही token रहता है |
| दूसरे user पर नहीं चलेगा | Token उसी email से जुड़ा है |
| Email spam नहीं | एक user को 60 सेकंड में एक email; एक email पर 3/मिनट, एक IP से 5/मिनट |
| Brute force नहीं | Reset / validate: एक IP से 10/मिनट |
| User enumeration नहीं | "Email registered है या नहीं" — जवाब हमेशा एक जैसा |
| Disabled account | Reset link नहीं जाता |

---

## 4. Files

### Backend
| File | काम |
|---|---|
| `app/Http/Controllers/Api/V1/Auth/PasswordResetController.php` | `forgot`, `validateToken`, `reset` |
| `app/Providers/AppServiceProvider.php` | Reset link React पर खुले + email का design; rate limits; production fake-mailer warning |
| `app/Http/Controllers/Api/V1/HealthController.php` | नया `mail` check |
| `config/auth.php` | `AUTH_PASSWORD_RESET_EXPIRE` (default 60 मिनट) |
| `routes/api.php` | 3 नए routes |

| Method | URL | Rate limit |
|---|---|---|
| POST | `/api/v1/auth/forgot-password` | IP 5/मिनट, email 3/मिनट |
| POST | `/api/v1/auth/reset-password/validate` | IP 10/मिनट |
| POST | `/api/v1/auth/reset-password` | IP 10/मिनट |

### Frontend
| File | काम |
|---|---|
| `src/pages/auth/ForgotPasswordPage.tsx` | Email form → "Check your email" + 60 सेकंड बाद "Resend" |
| `src/pages/auth/ResetPasswordPage.tsx` | Link जाँच → नया password form → login page |
| `src/pages/auth/LoginPage.tsx` | "Forgot password?" link + reset के बाद success message |
| `src/lib/validation.ts` | `validateNewPassword()` — register और reset दोनों में एक ही नियम |

### Success और Error messages

| स्थिति | Message |
|---|---|
| Link भेजा (या account नहीं है) | If an account exists for this email, we have sent a password reset link. Please check your inbox. |
| गलत email format | Please enter a valid email address. |
| बहुत बार माँगा | Too many attempts. Please wait a minute and try again. |
| Link गलत / expired / इस्तेमाल हो चुका | **Link expired** — This password reset link is invalid or has expired. Please request a new one. |
| कमज़ोर password | Use 8+ characters with upper & lowercase letters and a number. |
| Password मेल नहीं खाते | Passwords do not match. |
| सफल | Your password has been reset. You can now log in with your new password. |

---

## 5. Email configuration — ध्यान से पढ़ें

### Local (आपका computer) — Mailpit

Laragon के साथ **Mailpit** आता है: यह एक नकली SMTP server है जो हर email को **पकड़ लेता है**,
असली inbox तक कुछ नहीं जाता। इसलिए test करते समय किसी असली व्यक्ति को गलती से email नहीं जाता।

`backend/.env` (local):
```env
MAIL_MAILER=smtp
MAIL_HOST=127.0.0.1
MAIL_PORT=1025
MAIL_USERNAME=null
MAIL_PASSWORD=null
MAIL_FROM_ADDRESS="noreply@webwhatsapp.test"
MAIL_FROM_NAME="${APP_NAME}"
```

Inbox देखें: **http://localhost:8025** (Laragon → Start All से Mailpit चालू होता है)

### Automated tests

`phpunit.xml` में `MAIL_MAILER=array` — tests में email memory में रहता है, कहीं नहीं जाता।
Tests `Notification::fake()` से जाँचते हैं कि सही email सही user को गया।

### Production (असली server) — असली email service ज़रूरी

Production में **`MAIL_MAILER=log` या `array` कभी नहीं** — उनसे email असल में जाता ही नहीं
(user को reset link कभी नहीं मिलेगा)। इससे बचाव के लिए दो सुरक्षा जोड़ी हैं:
1. Production में fake mailer हो तो app **critical log** लिखता है
2. `GET /api/v1/health` में `mail` check **fail** (503) — monitoring तुरंत पकड़ लेगी

कोई एक transactional email service चुनें — Amazon SES, Brevo, Postmark, Mailgun, Zoho ZeptoMail।
उनके dashboard से SMTP details मिलेंगी। Server की `.env` में (Git में कभी नहीं):

```env
MAIL_MAILER=smtp
MAIL_SCHEME=smtps            # या null + port 587 (STARTTLS)
MAIL_HOST=<provider का SMTP host>
MAIL_PORT=465
MAIL_USERNAME=<provider से मिला username>
MAIL_PASSWORD=<provider से मिला SMTP password>
MAIL_FROM_ADDRESS="noreply@आपका-domain.com"
MAIL_FROM_NAME="${APP_NAME}"
FRONTEND_URL=https://app.आपका-domain.com    # reset link इसी पर खुलेगा
```

Emails spam में न जाएँ, इसके लिए अपने domain के DNS में provider के बताए records जोड़ें:
- **SPF** — कौन-से servers आपके domain से email भेज सकते हैं
- **DKIM** — email पर digital signature
- **DMARC** — SPF/DKIM fail हो तो क्या करना है

Production में emails को queue से भेजना बेहतर है (user को इंतज़ार न करना पड़े) — यह queue workers वाले step में करेंगे।

---

## 6. खुद test कैसे करें

### Automatic tests (19 नए — 18 password reset + 1 health; कुल 105)

```powershell
cd C:\laragon\www\webwhatsapp\backend
php artisan test --filter=PasswordResetTest
```

जाँच: link React page पर खुलता है, DB में सिर्फ़ hash, अनजान/disabled email पर वही जवाब और कोई email नहीं,
60 सेकंड throttle, rate limit, link valid/invalid, 60 मिनट बाद expired, सफल reset (नया password चले, पुराना नहीं,
token delete, remember token बदले, audit log), link एक ही बार, नया link माँगने पर पुराना बेकार,
दूसरे email पर token नहीं चलता, password validation (5 cases), reset के बाद दूसरी sessions logout,
production में fake mailer पर health fail।

### Browser + Mailpit में

1. Laragon → **Start All**; backend `php artisan serve`, frontend `npm run dev`
2. http://localhost:5173/login → **Forgot password?** → अपना email → **Send reset link**
3. http://localhost:8025 खोलें → "Reset your password" email → **Reset password** बटन
4. नया password डालें → **Reset password** → login page पर हरा message
5. नए password से login करें ✔
6. वही email link दोबारा खोलें → **Link expired** ✔
