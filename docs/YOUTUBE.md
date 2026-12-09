# YouTube Lead Tracking (Step 21)

YouTube से **कोई personal lead information नहीं मिलती** — न viewers, न commenters, न subscribers के नाम / phone / email।
इसलिए यह module दो हिस्सों में है:

| हिस्सा | Data कहाँ से | क्या मिलता है |
|---|---|---|
| Channel analytics (optional) | Official YouTube Data API v3 + YouTube Analytics API v2 (OAuth, read-only) | Views, watch time, avg. view duration, subscribers gained/lost, likes, comments, shares, traffic sources, top videos — सब **aggregate** |
| Lead attribution | हमारे tracking links + website form | Lead (जो व्यक्ति खुद form भरे) + कौन-सा video / campaign / placement |

```
YouTube video description
   └─ https://<app>/api/public/t/6skzyxb           (tracking link, click गिना जाता है)
        └─ 302 → https://customer-site.com/contact?utm_source=youtube&utm_medium=video
                  &utm_campaign=diwali-sale&utm_content=<videoId>&ytc=<click id>
              └─ embed.js UTM + ytc को localStorage में 30 दिन रखता है
                   └─ form submit → POST /api/public/forms/{key} → Lead (source YouTube, UTM, video)
```

## Setup (platform admin)

1. Google Cloud Console → project → **YouTube Data API v3** और **YouTube Analytics API** enable करें।
2. OAuth consent screen: scopes `youtube.readonly`, `yt-analytics.readonly` (दोनों *sensitive* — production में Google verification ज़रूरी; Testing mode में refresh token 7 दिन में expire होता है)।
3. OAuth client (Web application) → Authorized redirect URI: `<FRONTEND_URL>/integrations/youtube/callback`
4. `.env` (कभी git में नहीं):
   ```
   GOOGLE_CLIENT_ID=
   GOOGLE_CLIENT_SECRET=
   YOUTUBE_DAILY_QUOTA=10000          # Google Cloud project का quota
   YOUTUBE_TENANT_DAILY_QUOTA=300     # एक workspace का रोज़ का हिस्सा
   TRACKING_LINK_BASE_URL=            # खाली = APP_URL/api/public/t (custom short domain भी लगा सकते हैं)
   ```
5. Scheduler चालू हो: `youtube:check-channels` रोज़ 05:00।

Client id / secret न हो तब भी tracking links और website forms पूरी तरह काम करते हैं।

## OAuth security

- Authorization Code + **PKCE (S256)** + random `state` (cache में 10 मिनट, उसी tenant + user से बंधा)।
- सिर्फ़ 2 read-only scopes; दोनों grant न हों तो token उसी समय revoke, कुछ save नहीं।
- `access_type=offline` → refresh token; दोनों tokens DB में **encrypted** (`encrypted` cast), API response / logs में कभी नहीं।
- Tokens `Authorization: Bearer` header में भेजे जाते हैं, URL में नहीं।
- Access token expire / 401 → refresh token से अपने-आप नया।
- `invalid_grant` (user ने access हटाया, password बदला, 6 महीने unused, Testing mode) → channel **Needs reconnect** + connect करने वाले को एक email।
- Disconnect → Google पर token **revoke** + channel row और cache मिटाए; links / forms / leads रहते हैं।
- Connect / disconnect: `integrations.manage`; analytics देखना: `reports.view` / `lead_sources.manage` / `integrations.manage`।

## API quota

YouTube Data API का default quota **10,000 units / दिन / Google Cloud project** है (सभी tenants का साझा), Pacific Time की आधी रात reset।

| Call | Units | कब |
|---|---|---|
| `channels.list` | 1 | connect, Refresh, रोज़ का check |
| `playlistItems.list` + `videos.list` | 1 + 1 | recent / top videos (cached) |
| `search.list` | 100 | **इस्तेमाल नहीं करते** |
| Analytics `reports.query` | Data API quota में नहीं | cached 6 घंटे |

- Platform: quota का 90% (10% reserve); हर workspace: `YOUTUBE_TENANT_DAILY_QUOTA`।
- Limit पार → HTTP 429 `reason: quota`, UI पुराना / cached data दिखाता है।
- Google `quotaExceeded` / `dailyLimitExceeded` लौटाए → PT midnight तक सारी Data API calls बंद (बेकार calls नहीं)।
- `rateLimitExceeded` / 5xx → transient (रोज़ का check अगले दिन दोबारा)।
- ज़्यादा quota के लिए Google का *YouTube API Services – Audit and Quota Extension Form*।

## Data policy (YouTube API Services Developer Policies)

- Analytics सिर्फ़ cache में (6 घंटे), DB में नहीं।
- Channel statistics (subscribers / views / videos) DB में — रोज़ refresh; **30 दिन** से पुराने हों तो हटाए जाते हैं।
- Disconnect पर सारा YouTube data मिटाया जाता है।
- App की Privacy Policy में Google / YouTube data use, revoke link (https://myaccount.google.com/permissions) और YouTube Terms का ज़िक्र ज़रूरी।

## Tracking links

- `GET /api/public/t/{code}` — 7-character code, 302 redirect।
- Saved per click: random `click_id` (ULID), referrer host (जैसे `m.youtube.com`), mobile/desktop, समय। **IP, cookie, user-agent save नहीं होते।**
- Bots / link-preview crawlers (WhatsApp, Facebook, Telegram…) गिने नहीं जाते।
- Paused link redirect करता रहता है (पुराने videos टूटते नहीं), बस गिनती नहीं।
- Video field: `youtube.com/watch?v=`, `youtu.be/`, `/shorts/`, `/live/`, `/embed/` या 11-char ID।
- Rate limit: 120 clicks/min/IP।

## Website forms

- `POST /api/public/forms/{key}` — JSON या साधारण HTML form (form-encoded; तब `redirect_url` / वापस referer पर)।
- Fields: `name, phone, email, company, message, utm_source, utm_medium, utm_campaign, utm_content, utm_term, ytc, page_url` (phone या email ज़रूरी)।
- Spam से बचाव: allowed domains (Origin/Referer, subdomains सहित), honeypot `_hp`, 10/min/IP + 300/hour/form, key rotate।
- CORS: `/api/public/*` पर `PublicCors` (कोई भी origin, बिना credentials); `config/cors.php` अब सिर्फ़ `api/v1/*`।
- Attribution क्रम: `ytc` click (उसी workspace का) → form में आए `utm_*` (`LeadSource::matchUtm`, `yt` → YouTube) → "Website"।
- उसी phone / email की open lead हो → नई lead नहीं, timeline में "Submitted website form again"।
- `custom_attributes.tracking`: form, page, link, video id / title, placement, click id।

## Tables

`youtube_channels`, `tracking_links`, `tracking_link_clicks`, `website_forms` — सब `tenant_id` + TenantScope। Public routes पहले link / form ढूँढते हैं, फिर उसी tenant के `runAs()` में काम करते हैं; दूसरे workspace का `ytc` कभी जुड़ता नहीं।

## Tests

`tests/Feature/Integrations/YouTubeTrackingTest.php` (15) — Google APIs `Http::fake`: PKCE / state / scopes, encrypted tokens, analytics + cache, token refresh, `invalid_grant` → reconnect email, quota (tenant + Google), tracking redirect / privacy / bots, form attribution, duplicates, domain / honeypot / tenant isolation, embed + key rotate, disconnect + revoke, 30-दिन data purge।
