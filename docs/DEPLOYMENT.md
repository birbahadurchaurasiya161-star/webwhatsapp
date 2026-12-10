# Production Deployment (Live Server)

यह guide एक Linux VPS (Ubuntu 24.04) पर WebWhatsApp को live करने के लिए है। Local setup के लिए `docs/SETUP-WINDOWS.md` देखें।

```
https://app.example.com  ──▶ nginx ──▶ frontend/dist (React, static files)
https://api.example.com  ──▶ nginx ──▶ php-fpm ──▶ Laravel (backend/public)
                                  └──▶ /app (websocket) ──▶ Reverb :8080
supervisor ──▶ queue:work (emails, WhatsApp sending, webhooks)   ·   reverb:start
cron (हर मिनट) ──▶ schedule:run (reminders, campaigns, billing, health checks)
MySQL 8 · Redis 7
```

> Domains उदाहरण हैं (`app.` और `api.`)। दोनों एक ही parent domain पर हों, ताकि login cookie काम करे।

---

## 1. Server पर ज़रूरी software

| Software | Version |
|---|---|
| PHP + php-fpm | 8.3+ (extensions: mbstring, xml, curl, zip, gd, intl, bcmath, mysql, redis) |
| Composer | 2.x |
| Node.js | 22 LTS (सिर्फ़ frontend build के लिए) |
| MySQL | 8.x |
| Redis | 6+ |
| nginx, supervisor, certbot | latest |

---

## 2. Code और dependencies

```bash
cd /var/www
git clone <your-repo-url> webwhatsapp
cd webwhatsapp/backend
composer install --no-dev --optimize-autoloader
cp .env.example .env
php artisan key:generate
```

## 3. `backend/.env` (production values)

`.env.example` की हर line में comment है। Production में ये ज़रूर बदलें:

```env
APP_ENV=production
APP_DEBUG=false
APP_URL=https://api.example.com
FRONTEND_URL=https://app.example.com
LOG_LEVEL=warning

SANCTUM_STATEFUL_DOMAINS=app.example.com
SESSION_DOMAIN=.example.com
SESSION_SECURE_COOKIE=true

DB_DATABASE=webwhatsapp
DB_USERNAME=webwhatsapp
DB_PASSWORD=<strong password>

QUEUE_CONNECTION=redis
CACHE_STORE=redis
MAIL_MAILER=smtp            # असली SMTP (log नहीं)

# Super admin
ADMIN_REQUIRE_2FA=          # खाली = production में on
ADMIN_IDLE_TIMEOUT_MINUTES=30
ADMIN_ALLOWED_IPS=          # चाहें तो अपने office / VPN का IP
TRUSTED_PROXIES=            # Cloudflare / load balancer के पीछे हो तो उसके IP या *

# Payments — पहले test mode में पूरा flow जाँचें, फिर live
WEBSIKHPAY_MODE=live
WEBSIKHPAY_LIVE_BASE_URL=https://indexi.site
WEBSIKHPAY_LIVE_USER_TOKEN=<from WebsikhPay dashboard>

# Meta (WhatsApp / Facebook / Instagram), Google (YouTube), Reverb, Pexels… — .env.example देखें
```

**Secrets सिर्फ़ server की `.env` में।** Git, frontend की `.env` (`VITE_*` browser में दिखते हैं) या database में कभी नहीं।

## 4. Database और storage

```bash
php artisan migrate --force
php artisan db:seed --class=PermissionSeeder --force
php artisan db:seed --class=RoleSeeder --force
php artisan db:seed --class=SubscriptionPlanSeeder --force
php artisan storage:link
chown -R www-data:www-data storage bootstrap/cache
```

> `DemoDataSeeder` production में **न चलाएँ** (demo users और known password बनाता है)।

पहला super admin (उसी server पर):

```bash
php artisan tinker --execute="App\Models\User::where('email','you@company.com')->first()->forceFill(['is_super_admin'=>true])->save();"
```

वह user पहले normal registration से बना होना चाहिए और email verified हो। Production में `/admin/login` के बाद पहले **Security → Two-factor sign-in** set करना ज़रूरी होगा।

## 5. Caches (हर deploy पर)

```bash
php artisan optimize        # config, routes, events, views cache
```

`.env` बदलने के बाद फिर से `php artisan optimize` चलाएँ।

## 6. Frontend build

```bash
cd ../frontend
cp .env.example .env
# .env: VITE_API_URL=https://api.example.com/api/v1   (कोई secret नहीं)
npm ci
npm run build                # → frontend/dist
```

## 7. nginx

**API** (`/etc/nginx/sites-available/api.example.com`):

```nginx
server {
    server_name api.example.com;
    root /var/www/webwhatsapp/backend/public;
    index index.php;
    client_max_body_size 20M;

    location / { try_files $uri $uri/ /index.php?$query_string; }
    location ~ \.php$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;
    }
    # Reverb websockets (realtime inbox)
    location /app {
        proxy_http_version 1.1;
        proxy_set_header Upgrade $http_upgrade;
        proxy_set_header Connection "Upgrade";
        proxy_set_header Host $host;
        proxy_pass http://127.0.0.1:8080;
    }
    location ~ /\.(?!well-known) { deny all; }
}
```

Laravel हर API response पर security headers खुद लगाता है (`SecurityHeaders` middleware)।

**Frontend** (`/etc/nginx/sites-available/app.example.com`):

```nginx
server {
    server_name app.example.com;
    root /var/www/webwhatsapp/frontend/dist;
    index index.html;

    location / { try_files $uri /index.html; }      # React router
    location /assets/ { expires 1y; add_header Cache-Control "public, immutable"; }

    add_header X-Content-Type-Options nosniff always;
    add_header X-Frame-Options DENY always;
    add_header Referrer-Policy strict-origin-when-cross-origin always;
    add_header Strict-Transport-Security "max-age=31536000; includeSubDomains" always;
}
```

HTTPS: `certbot --nginx -d app.example.com -d api.example.com`

## 8. Queue worker और Reverb (supervisor)

`/etc/supervisor/conf.d/webwhatsapp.conf`:

```ini
[program:webwhatsapp-queue]
command=php /var/www/webwhatsapp/backend/artisan queue:work redis --sleep=3 --tries=3 --max-time=3600
user=www-data
numprocs=2
process_name=%(program_name)s_%(process_num)02d
autostart=true
autorestart=true
stopwaitsecs=3600
stdout_logfile=/var/www/webwhatsapp/backend/storage/logs/queue.log

[program:webwhatsapp-reverb]
command=php /var/www/webwhatsapp/backend/artisan reverb:start --host=127.0.0.1 --port=8080
user=www-data
autostart=true
autorestart=true
stdout_logfile=/var/www/webwhatsapp/backend/storage/logs/reverb.log
```

```bash
supervisorctl reread && supervisorctl update
```

## 9. Scheduler (cron)

`crontab -u www-data -e`:

```cron
* * * * * cd /var/www/webwhatsapp/backend && php artisan schedule:run >> /dev/null 2>&1
```

Admin → **System & logs** में "Scheduler · OK" दिखना चाहिए (हर मिनट heartbeat)।

## 10. बाहर की services में URLs

| Service | कहाँ | URL |
|---|---|---|
| Meta app → WhatsApp → Configuration | Callback URL | `https://api.example.com/api/v1/webhooks/meta/whatsapp` |
| Meta app → Webhooks (Page → leadgen) | Callback URL | `https://api.example.com/api/v1/webhooks/meta/leadgen` |
| Meta app → Instagram webhooks | Callback URL | `https://api.example.com/api/v1/webhooks/meta/instagram` |
| Meta app → Data deletion / Deauthorize | URLs | `…/webhooks/meta/data-deletion`, `…/webhooks/meta/deauthorize` |
| Google Cloud → OAuth client | Redirect URI | `https://app.example.com/integrations/youtube/callback` |
| WebsikhPay → API Details | Webhook URL | `https://api.example.com/api/v1/webhooks/websikhpay` |

Verify token = `.env` का `META_WEBHOOK_VERIFY_TOKEN`। हर integration की पूरी जानकारी उसकी doc में (`docs/WHATSAPP_WEBHOOKS.md`, `docs/FACEBOOK_LEAD_ADS.md`, `docs/INSTAGRAM.md`, `docs/YOUTUBE.md`, `docs/BILLING.md`)।

## 11. Go-live checklist

```bash
cd /var/www/webwhatsapp/backend
php artisan app:production-check
```

यह command सिर्फ़ पढ़ता है (कोई secret print नहीं करता) और बताता है क्या ठीक करना है: debug off, https, secure cookie, असली mail, async queue, 2FA, Meta secrets, WebsikhPay mode, DB / cache / queue / scheduler / storage। **FAIL** हो तो exit code 1 — deploy script में इस्तेमाल कर सकते हैं।

फिर हाथ से:

- [ ] `/admin/login` → 2FA setup → System & logs में सब OK
- [ ] एक test business register → email verification mail आया
- [ ] WhatsApp connect → test message भेजा और delivery status आया
- [ ] WebsikhPay: पहले `WEBSIKHPAY_MODE=test` में एक payment, फिर live में ₹1 वाला असली plan / छोटा payment → invoice बना
- [ ] `https://api.example.com/up` → 200

## 12. Updates (नया code)

```bash
cd /var/www/webwhatsapp && git pull
cd backend && composer install --no-dev --optimize-autoloader
php artisan migrate --force
php artisan optimize
php artisan queue:restart          # workers नया code लें
supervisorctl restart webwhatsapp-reverb
cd ../frontend && npm ci && npm run build
```

## 13. Backups

- MySQL: रोज़ `mysqldump --single-transaction webwhatsapp | gzip > /backups/db-$(date +%F).sql.gz` (कम से कम 14 दिन रखें, server से बाहर भी copy)।
- Files: `backend/storage/app` (uploads, WhatsApp media, designs)।
- `.env` की एक सुरक्षित copy (password manager में) — इसके बिना encrypted tokens (`APP_KEY`) वापस नहीं मिलते।

## 14. Logs और monitoring

- Admin → **System & logs**: service checks, errors, `laravel.log` viewer (secrets छिपे), failed jobs retry।
- `storage/logs/laravel.log` बड़ा हो तो `LOG_CHANNEL=daily` और `LOG_DAILY_DAYS=14`।
- Uptime monitor (UptimeRobot आदि) से `https://api.example.com/up` हर 5 मिनट।
