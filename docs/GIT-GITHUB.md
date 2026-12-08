# Step 5 — Git & GitHub Setup

> Git = आपके कंप्यूटर पर code के "save points" (commits)।
> GitHub = इंटरनेट पर उन save points की सुरक्षित copy (backup + team के साथ काम)।
>
> **सबसे बड़ा नियम: API keys, passwords, tokens कभी GitHub पर नहीं जाएँगे।**

---

## मौजूदा स्थिति

| काम | हालत |
|---|---|
| 1. Git initialize | ✅ Step 3 में हो चुका (`C:\laragon\www\webwhatsapp`, branch `main`) |
| 2. `.gitignore` | ✅ बना + Step 5 में और मज़बूत किया |
| 3. `.env` / credentials सुरक्षा | ✅ जाँचा — कोई secret commit नहीं हुआ |
| 4. Initial commit | ✅ हो चुका (अब कुल 3 commits) |
| 5. GitHub repository | ⏳ आपको बनानी है (नीचे steps) |
| 6. Push | ⏳ repository बनने के बाद |

```
9d5ed26  Harden root .gitignore against credentials and dumps
0b3de71  Add React frontend connected to Laravel health API
b6dabce  Set up Laravel 13 API backend with health check
```

---

## 1. Git Initialize — कैसे किया गया

```powershell
cd C:\laragon\www\webwhatsapp
```
```powershell
git init
```
`git init` → इस folder में एक छुपा `.git` folder बनाता है। यही Git का "database" है जिसमें सारे save points रहते हैं।

एक बार की पहचान (Step 2 में की थी):
```powershell
git config --global user.name "webwhatsapp"
```
```powershell
git config --global user.email "your-github-email@example.com"
```
> GitHub पर commits आपके account से तभी जुड़ेंगे जब यह email आपके GitHub account में जुड़ा हो।

---

## 2. `.gitignore` — क्या है?

एक text file जो Git को बताती है: "इन files को कभी save/upload मत करना।"

हमारे project में तीन `.gitignore` हैं:

| File | क्या रोकती है |
|---|---|
| `.gitignore` (root) | सभी `.env`, keys, certificates, DB dumps, `node_modules`, `vendor`, build files |
| `backend/.gitignore` | Laravel की अपनी: `.env`, `vendor`, `storage/*.key`, `auth.json`, logs |
| `frontend/.gitignore` | `node_modules`, `dist`, `*.local` |

Root `.gitignore` के मुख्य हिस्से:
```gitignore
.env            # असली secrets
.env.*          # .env.production, .env.local …
!.env.example   # नमूना — यह Git में जाएगा
*.pem  *.key    # private keys / certificates
*.sql  *.sqlite # database dumps (customer data)
credentials*.json  auth.json
node_modules/  vendor/  dist/
```

---

## 3. `.env` और Credentials की सुरक्षा

### `.env` vs `.env.example`

| File | GitHub पर? | क्या होता है |
|---|---|---|
| `backend/.env` | ❌ कभी नहीं | असली `APP_KEY`, DB password, आगे WhatsApp token, payment keys |
| `backend/.env.example` | ✅ हाँ | सिर्फ़ नाम, values खाली — नए developer के लिए नमूना |
| `frontend/.env` | ❌ नहीं | API URL |
| `frontend/.env.example` | ✅ हाँ | नमूना |

**नया secret जोड़ने का सही तरीका (जैसे आगे WhatsApp token):**
1. `backend/.env` में असली value: `WHATSAPP_ACCESS_TOKEN=EAAG...`
2. `backend/.env.example` में खाली नाम: `WHATSAPP_ACCESS_TOKEN=`
3. Code में हमेशा `config()`/`env()` से पढ़ें — **code के अंदर कभी secret न लिखें**

### जाँच के commands (हर push से पहले की आदत डालें)

कोई file ignore हो रही है या नहीं:
```powershell
git check-ignore -v backend/.env
```
→ कुछ दिखे = ignored ✅। कुछ न दिखे = ⚠️ Git में जा सकती है।

Git में कौन-सी env files हैं:
```powershell
git ls-files | Select-String "\.env"
```
→ सिर्फ़ `.env.example` दिखनी चाहिए।

Commit से पहले देखें क्या जा रहा है:
```powershell
git status
```
```powershell
git diff --cached --name-only
```

### Step 5 में किया गया audit (नतीजा: साफ़ ✅)
- Git में सिर्फ़ `backend/.env.example`, `frontend/.env.example`
- पूरे code + पूरी history में `APP_KEY`, Facebook/WhatsApp token (`EAA…`), Stripe/Razorpay keys, GitHub tokens, AWS keys, private keys — **कुछ नहीं मिला**
- Test: `backend/.env`, `frontend/.env`, `.env.production`, `*.key`, `*.pem`, `dump.sql`, `auth.json` → सब ignored

### 🚨 अगर गलती से secret push हो जाए
1. **तुरंत वह key/password बदलें (rotate)** — Meta, payment gateway, DB सब जगह। सिर्फ़ file delete करना काफ़ी नहीं, क्योंकि history में रहती है और bots मिनटों में ढूँढ लेते हैं।
2. Laravel `APP_KEY` लीक हो: `php artisan key:generate` (पुराने encrypted data पर असर पड़ेगा — पहले पूछें)
3. फिर history से हटाना (मदद लें)।

---

## 4. Commit करना — रोज़ का तरीका

```powershell
git status
```
→ क्या बदला है, देखें।

```powershell
git add -A
```
→ सारे बदलाव "staging" में (ignored files अपने-आप छूट जाती हैं)।

```powershell
git commit -m "Add contacts import feature"
```
→ save point बना। Message में लिखें **क्या** बदला।

```powershell
git log --oneline
```
→ सारे save points की list।

---

## 5. GitHub Repository बनाना

1. https://github.com खोलें → Sign in (account नहीं है तो **Sign up**)
2. ऊपर दाईं ओर **+** → **New repository**
3. भरें:
   - **Repository name:** `webwhatsapp`
   - **Description:** `Multi-tenant WhatsApp Business API SaaS`
   - **Visibility: 🔒 Private** ← ज़रूर Private चुनें (यह आपका business code है)
   - **Add a README / .gitignore / license:** ❌ कुछ भी tick न करें (हमारे पास पहले से हैं; tick करने से push में conflict होगा)
4. **Create repository** दबाएँ
5. अगले page पर HTTPS URL copy करें, जैसा:
   `https://github.com/<your-username>/webwhatsapp.git`

### Security settings (सलाह)
- GitHub → Settings → **Password and authentication → Two-factor authentication** चालू करें
- Repository → Settings → **Code security → Secret scanning / Push protection** (उपलब्ध हो तो) चालू करें — कोई token गलती से push हो तो GitHub रोक देगा

---

## 6. GitHub पर Push करना

```powershell
cd C:\laragon\www\webwhatsapp
```

**(a) GitHub का पता जोड़ें** (एक बार):
```powershell
git remote add origin https://github.com/<your-username>/webwhatsapp.git
```
`remote` = दूसरी जगह की copy; `origin` = उसका नाम (परंपरा)।

```powershell
git remote -v
```
→ पता सही है, जाँचें।

**(b) Push करें** (पहली बार):
```powershell
git push -u origin main
```
- `push` = local commits GitHub पर भेजना
- `-u` = आगे से सिर्फ़ `git push` लिखना काफ़ी

**Login:** पहली बार browser में GitHub login window खुलेगी (Git Credential Manager)। **"Sign in with your browser"** चुनें और Authorize करें। Password terminal में **कभी** न डालें। Login एक बार ही होगा; Windows इसे सुरक्षित (Credential Manager में) याद रखता है।

**(c) आगे से रोज़:**
```powershell
git add -A
```
```powershell
git commit -m "your message"
```
```powershell
git push
```

**(d) जाँच:** GitHub पर repository खोलें → `backend/`, `frontend/`, `docs/` दिखें, लेकिन **`.env` कहीं न दिखे**।

---

## Problems & Solutions

| Error | हल |
|---|---|
| `remote origin already exists` | `git remote set-url origin <नया-URL>` |
| `rejected … fetch first` | GitHub repo में README बना दिया था → `git pull origin main --rebase --allow-unrelated-histories` फिर `git push` |
| `Repository not found` / 403 | URL गलत है, या दूसरे GitHub account से login है → Windows "Credential Manager" में `git:https://github.com` हटाकर दोबारा login |
| Login window नहीं खुली | `git config --global credential.helper manager` |
