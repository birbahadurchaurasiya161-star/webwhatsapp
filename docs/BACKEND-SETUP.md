# Step 3 — Laravel Backend Setup

> सिर्फ़ backend की नींव: project, database, `.env`, ज़रूरी packages, basic API और health-check।
> CRM / WhatsApp modules अभी **नहीं**।

---

## Folder Structure

```
C:\laragon\www\webwhatsapp\
├── docs\                  ← सारे guides (यह file भी)
├── backend\               ← Laravel 13 API (यह step)
└── frontend\              ← React app (आगे के step में)
```

---

## 1. Database बनाना

```powershell
mysql -u root -e "CREATE DATABASE IF NOT EXISTS webwhatsapp CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
```
```powershell
mysql -u root -e "CREATE DATABASE IF NOT EXISTS webwhatsapp_testing CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
```

| Database | काम |
|---|---|
| `webwhatsapp` | असली development data |
| `webwhatsapp_testing` | Automated tests के लिए (tests यहाँ data बनाते-मिटाते हैं, असली data सुरक्षित रहता है) |

> `utf8mb4` इसलिए ताकि emoji 😀 और हिंदी text सही सेव हों। WhatsApp messages में emoji बहुत आते हैं।

---

## 2. Laravel Project बनाना

```powershell
cd C:\laragon\www\webwhatsapp
```
```powershell
laravel new backend --no-interaction --pest --database=mysql
```

- `backend` — folder का नाम
- `--pest` — testing के लिए Pest framework (आसान syntax)
- `--database=mysql` — MySQL use करना है

**Version check:**
```powershell
cd backend
```
```powershell
php artisan --version
```
→ `Laravel Framework 13.45.0`

---

## 3. Environment Variables (`backend\.env`)

`.env` = project की गुप्त settings वाली file। **यह Git में कभी नहीं जाती।**
`.env.example` = उसी का नमूना (बिना passwords के) जो Git में जाता है।

बदली गई settings:

```env
APP_NAME="WebWhatsApp"
APP_URL=http://localhost:8000
FRONTEND_URL=http://localhost:5173

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=webwhatsapp
DB_USERNAME=root
DB_PASSWORD=

SESSION_DRIVER=redis
QUEUE_CONNECTION=redis
CACHE_STORE=redis
CACHE_PREFIX=webwhatsapp_cache_

REDIS_CLIENT=predis
REDIS_HOST=127.0.0.1
REDIS_PORT=6379
```

| Setting | मतलब |
|---|---|
| `APP_URL` | Backend का पता |
| `FRONTEND_URL` | React app का पता (आगे CORS/login में काम आएगा) |
| `DB_*` | MySQL से कनेक्शन |
| `SESSION_DRIVER=redis` | Login sessions Redis में (तेज़) |
| `QUEUE_CONNECTION=redis` | Background jobs (message भेजना आदि) Redis queue में |
| `CACHE_STORE=redis` | Cache Redis में |
| `REDIS_CLIENT=predis` | Windows पर PHP का redis extension नहीं है, इसलिए `predis` package |

> `.env` बदलने के बाद हमेशा चलाएँ: `php artisan config:clear`

---

## 4. ज़रूरी Packages (सिर्फ़ अभी जितने चाहिए)

```powershell
composer require predis/predis
```
```powershell
php artisan install:api
```

| Package | क्यों |
|---|---|
| `predis/predis` | Laravel ↔ Redis कनेक्शन (Windows-friendly) |
| `laravel/sanctum` (install:api से) | API login tokens + React SPA login |

`install:api` ने ये भी किया:
- `routes/api.php` बनाई
- `personal_access_tokens` table की migration बनाकर चला दी

और `app/Models/User.php` में `HasApiTokens` trait जोड़ा गया।

> Horizon, Reverb, Spatie Permission आदि **बाद के steps में** जब ज़रूरत होगी तब install करेंगे।

---

## 5. Basic API Route

**File:** `backend/routes/api.php`

| Method | URL | काम |
|---|---|---|
| GET | `/api/v1` | API की जानकारी |
| GET | `/api/v1/health` | Database / Redis / Cache की जाँच |
| GET | `/api/v1/user` | Login user (token ज़रूरी, नहीं तो 401) |

> `v1` prefix: भविष्य में बड़ा बदलाव (v2) आए तो पुराने clients नहीं टूटेंगे।

**Controller:** `backend/app/Http/Controllers/Api/V1/ApiInfoController.php`

---

## 6. Health-Check Endpoint

**Controller:** `backend/app/Http/Controllers/Api/V1/HealthController.php`

यह तीन चीज़ें जाँचता है:
1. **Database** — `SELECT 1` query
2. **Redis** — `PING`
3. **Cache** — एक value लिखकर वापस पढ़ना

| हालत | HTTP Code | `status` |
|---|---|---|
| सब ठीक | 200 | `ok` |
| कोई भी fail | 503 | `degraded` (+ किसका fail हुआ) |

> Error का पूरा message सिर्फ़ `APP_DEBUG=true` (local) में दिखता है; production में छुपा रहता है।

**Bonus:** `backend/bootstrap/app.php` में setting जोड़ी — API पर बिना login request आए तो सीधे JSON `401 Unauthenticated` मिले (login page पर redirect नहीं)।

---

## 7. API Test करना

### (A) Server चलाएँ
```powershell
cd C:\laragon\www\webwhatsapp\backend
```
```powershell
php artisan serve
```
Terminal में दिखेगा: `Server running on [http://127.0.0.1:8000]`। इस terminal को खुला रहने दें।

### (B) दूसरे terminal में test करें
```powershell
curl.exe -s http://localhost:8000/api/v1
```
```powershell
curl.exe -s http://localhost:8000/api/v1/health
```
```powershell
curl.exe -s http://localhost:8000/api/v1/user
```

या browser में खोलें: http://localhost:8000/api/v1/health

**Expected (8 Dec 2026 को चलाकर देखा):**

`/api/v1` → HTTP 200
```json
{"name":"WebWhatsApp API","version":"v1","environment":"local","server_time":"2026-12-08T05:15:31+00:00"}
```

`/api/v1/health` → HTTP 200
```json
{"status":"ok","app":"WebWhatsApp","checks":{"database":{"status":"ok"},"redis":{"status":"ok"},"cache":{"status":"ok"}}}
```

`/api/v1/user` → HTTP 401
```json
{"message":"Unauthenticated."}
```

### (C) Automated Tests
```powershell
php artisan test
```
→ **6 tests passed** (`tests/Feature/Api/V1/HealthCheckTest.php` में 4 नए tests, जिनमें "Redis बंद हो तो 503" भी शामिल)

---

## Problems & Solutions

| Problem | हल |
|---|---|
| health में `redis: fail` | Laragon → Start All, या Preferences → Services → Redis ✔ |
| health में `database: fail` | Laragon में MySQL चालू करें; `.env` में `DB_DATABASE=webwhatsapp` |
| `.env` बदला पर असर नहीं | `php artisan config:clear` |
| Port 8000 busy | `php artisan serve --port=8001` |
| `php` not recognized | Terminal बंद करके दोबारा खोलें (PATH) |

---

## इस step में बदली / बनी Files

| File | बदलाव |
|---|---|
| `backend/.env`, `backend/.env.example` | App name, MySQL DB, Redis, queue, cache, FRONTEND_URL |
| `backend/phpunit.xml` | Tests के लिए MySQL `webwhatsapp_testing` |
| `backend/app/Models/User.php` | `HasApiTokens` trait |
| `backend/routes/api.php` | `/api/v1`, `/api/v1/health`, `/api/v1/user` |
| `backend/app/Http/Controllers/Api/V1/ApiInfoController.php` | नया |
| `backend/app/Http/Controllers/Api/V1/HealthController.php` | नया |
| `backend/bootstrap/app.php` | API guests को JSON 401 |
| `backend/tests/Feature/Api/V1/HealthCheckTest.php` | नया (4 tests) |
