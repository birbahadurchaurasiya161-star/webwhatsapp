# Development Environment Setup — Windows (Beginner Guide)

> Step 2 — सिर्फ़ tools install/setup करना है। Application अभी नहीं बनाएँगे।

---

## आपके कंप्यूटर की मौजूदा स्थिति (8 Dec 2026 को check किया)

आपके पास **Laragon** पहले से installed है (`C:\laragon`)। Laragon एक पैकेज है जिसमें PHP, MySQL, Redis, Node.js, Composer सब एक साथ आते हैं। इसलिए हमें ज़्यादातर चीज़ें नई install नहीं करनी, बस **सही setting** करनी है।

| Tool | आपके पास | ज़रूरी version | हालत |
|---|---|---|---|
| PHP | 8.3.37 और 8.6.0 (Laragon में) | 8.3+ | ✅ मौजूद — 8.3 चुनना है |
| Composer | 2.10.3 (Laragon में) | 2.x | ✅ मौजूद |
| Laravel Installer | — | latest | ❌ install करना है |
| Node.js | v22.23.5 (Laragon में) | 22 LTS | ✅ मौजूद |
| MySQL | 8.4.3 (Laragon में) | 8.x | ✅ मौजूद |
| Redis | 5.0.14 (Laragon में) | कोई भी (dev के लिए) | ✅ मौजूद — चालू करना है |
| Git | 2.56.1 | 2.x | ✅ installed |
| VS Code | 1.149 | latest | ✅ installed — extensions बाकी |

**बाकी काम:**
1. Laragon को Windows PATH में जोड़ना, ताकि `php`, `composer`, `node` किसी भी terminal में चलें। अभी ये नहीं चलते।
2. PHP 8.3 चुनना
3. PHP का `zip` extension चालू करना
4. Redis service चालू करना
5. Laravel Installer install करना
6. Git में अपना नाम/email सेट करना
7. VS Code extensions install करना

---

## Step 0 — Laragon सेट करना (सबसे पहले)

### 0.1 Laragon खोलें
Start Menu → **Laragon** → खोलें।

### 0.2 PHP 8.3 चुनें
Laragon window में **right-click** (या ऊपर Menu button) → **PHP** → **Version** → `php-8.3.37-Win32-vs16-x64` चुनें।

> PHP 8.6 बहुत नया है और कई packages अभी उसके साथ ठीक से नहीं चलते। 8.3 सबसे सुरक्षित है।

### 0.3 `zip` extension चालू करें
Right-click → **PHP** → **Extensions** → **zip** पर click करें (✔ लग जाएगा)।

> Composer और Laravel installer को packages unzip करने के लिए `zip` चाहिए।

### 0.4 Redis चालू करें
Right-click → **Preferences** → **Services & Ports** tab → **Redis** को ✔ करें → Close।

### 0.5 Laragon को PATH में जोड़ें (बहुत ज़रूरी)
Right-click → **Tools** → **Path** → **Add Laragon to Path**।

### 0.6 सब services start करें
Laragon में **Start All** button दबाएँ। Apache/Nginx, MySQL और Redis हरे हो जाने चाहिए।

### 0.7 Terminal दोबारा खोलें
PATH बदलने के बाद **सभी पुराने terminal और VS Code बंद करें**, फिर नया खोलें। नहीं तो नए commands नहीं मिलेंगे।

> **Terminal कौन-सा?** VS Code का terminal (`Ctrl + ~`) या Windows PowerShell। आगे के सभी commands PowerShell में चलाने हैं।

---

## 1. PHP 8.3+

**Install:** Laragon में पहले से है (Step 0.2 में चुना)।

**Verify:**
```powershell
php -v
```
दिखना चाहिए: `PHP 8.3.37 (cli) ...`

```powershell
php -m
```
इस list में ये सब होने चाहिए: `curl, fileinfo, intl, mbstring, openssl, pdo_mysql, zip, bcmath, gd, sodium, tokenizer, xml`

**अगर `php` नहीं मिलता:** Step 0.5 और 0.7 दोबारा करें।

---

## 2. Composer

**Install:** Laragon में पहले से है।

> Composer = PHP का "Play Store"। Laravel और दूसरे PHP packages इसी से आते हैं।

**Verify:**
```powershell
composer -V
```
दिखना चाहिए: `Composer version 2.x.x`

---

## 3. Laravel 13 (Laravel Installer)

Laravel project हम **अगले step** में बनाएँगे। अभी सिर्फ़ **Laravel Installer** install करना है। यह एक tool है जो `laravel new` command देता है।

**Install:**
```powershell
composer global require laravel/installer
```

**Composer global folder को PATH में जोड़ें** (एक बार):
```powershell
[Environment]::SetEnvironmentVariable('Path', [Environment]::GetEnvironmentVariable('Path','User') + ";$env:APPDATA\Composer\vendor\bin", 'User')
```
फिर terminal **बंद करके दोबारा खोलें**।

**Verify:**
```powershell
laravel --version
```
दिखना चाहिए: `Laravel Installer 5.x.x`

> Laravel 13 के लिए PHP 8.3+ ज़रूरी है। Step 1 में यह पहले ही पक्का हो चुका है।

---

## 4. Node.js (npm के साथ)

**Install:** Laragon में Node v22 (LTS) पहले से है।

> Node.js React/TypeScript code को build करने और Vite dev server चलाने के लिए चाहिए।

**Verify:**
```powershell
node -v
```
दिखना चाहिए: `v22.x.x`
```powershell
npm -v
```
दिखना चाहिए: `10.x.x` या उससे ऊपर।

---

## 5. MySQL

**Install:** Laragon में MySQL 8.4.3 पहले से है।

**Default login:** username `root`, password **खाली**। यह सिर्फ़ local computer के लिए है; production में strong password होगा।

**Verify (Laragon में Start All के बाद):**
```powershell
mysql -u root -e "SELECT VERSION();"
```
दिखना चाहिए: `8.4.3`

**GUI से देखना:** Laragon → **Database** button → HeidiSQL खुलेगा। यहाँ से tables आँखों से देख सकते हैं।

> Project का database (`webwhatsapp`) हम अगले step में बनाएँगे।

---

## 6. Redis

**Install:** Laragon में Redis पहले से है (Step 0.4 में चालू किया)।

> Redis = बहुत तेज़ memory-database। हम इसे queue (background jobs), cache और rate-limit के लिए use करेंगे।

**Verify:**
```powershell
redis-cli ping
```
दिखना चाहिए: `PONG`

**ध्यान दें (Windows की सीमाएँ):**
- Laragon का Redis 5.0 पुराना Windows port है। **Development के लिए ठीक है**; production (Linux server) पर Redis 7+ लगाएँगे।
- PHP का `redis` extension Windows पर नहीं है, इसलिए Laravel में **`predis`** package use करेंगे (`REDIS_CLIENT=predis`)। यह अगले step में होगा।
- **Laravel Horizon Windows पर नहीं चलता** (उसे `pcntl` चाहिए, जो सिर्फ़ Linux/Mac पर है)। Local पर queue के लिए `php artisan queue:work` चलाएँगे; Horizon सिर्फ़ production server पर। Architecture में कोई बदलाव नहीं।

---

## 7. Git

**Install:** पहले से installed है (2.56.1)।

> Git = code का "save point" system। हर step के बाद code सुरक्षित सेव करेंगे और बाद में GitHub पर भेज सकेंगे।

**Verify:**
```powershell
git --version
```

**एक बार अपनी पहचान सेट करें** (अपना नाम और email डालें):
```powershell
git config --global user.name "Your Name"
```
```powershell
git config --global user.email "you@example.com"
```
```powershell
git config --global init.defaultBranch main
```
```powershell
git config --global core.autocrlf true
```

**Verify:**
```powershell
git config --global --list
```

---

## 8. VS Code

**Install:** पहले से installed है (1.149)।

**Verify:**
```powershell
code --version
```

**ज़रूरी Extensions** (एक-एक करके चलाएँ):
```powershell
code --install-extension laravel.vscode-laravel
```
```powershell
code --install-extension bmewburn.vscode-intelephense-client
```
```powershell
code --install-extension bradlc.vscode-tailwindcss
```
```powershell
code --install-extension dbaeumer.vscode-eslint
```
```powershell
code --install-extension esbenp.prettier-vscode
```
```powershell
code --install-extension mikestead.dotenv
```

| Extension | काम |
|---|---|
| Laravel (official) | Routes, views, config पर autocomplete |
| PHP Intelephense | PHP code में गलती और suggestions |
| Tailwind CSS IntelliSense | Tailwind classes का autocomplete |
| ESLint | TypeScript/React code की गलतियाँ |
| Prettier | Code अपने-आप सुंदर format |
| DotENV | `.env` file में रंग |

**Verify:**
```powershell
code --list-extensions
```

**Project खोलना:**
```powershell
code C:\laragon\www\webwhatsapp
```

---

## ✅ Final Check — सब एक साथ

नया PowerShell खोलकर यह चलाएँ:
```powershell
php -v; composer -V; laravel --version; node -v; npm -v; mysql -u root -e "SELECT VERSION();"; redis-cli ping; git --version; code --version
```

हर line में version आना चाहिए, और Redis के लिए `PONG`। कोई भी `is not recognized` error आए तो नीचे देखें।

---

## Problems & Solutions

| Error | हल |
|---|---|
| `'php' is not recognized` | Laragon → Tools → Path → Add Laragon to Path, फिर terminal बंद करके खोलें |
| `php -v` 8.6 दिखाए | Laragon → PHP → Version → 8.3 चुनें, PATH दोबारा Add करें |
| `laravel` not recognized | Step 3 का PATH command चलाएँ, terminal दोबारा खोलें |
| `mysql` connect error | Laragon में Start All दबाएँ |
| `redis-cli ping` → connection refused | Preferences → Services → Redis ✔, फिर Start All |
| Composer: "zip extension missing" | Laragon → PHP → Extensions → zip ✔ |
| PowerShell: "running scripts is disabled" | `Set-ExecutionPolicy -Scope CurrentUser RemoteSigned` |

---

## Appendix — बिना Laragon के (नए कंप्यूटर के लिए)

अगर कभी किसी नए कंप्यूटर पर setup करना हो:
- **PHP + Composer + Laravel installer:** laravel.com/docs/installation पर दिया Windows वाला `php.new` command (PowerShell, as Administrator)
- **Node.js:** nodejs.org → LTS installer
- **MySQL:** dev.mysql.com → MySQL Installer for Windows
- **Redis:** Windows के लिए Memurai, या WSL2 में Redis
- **Git:** git-scm.com/download/win
- **VS Code:** code.visualstudio.com

> लेकिन आपके कंप्यूटर पर Laragon सबसे आसान रास्ता है, उसी से आगे चलेंगे।
