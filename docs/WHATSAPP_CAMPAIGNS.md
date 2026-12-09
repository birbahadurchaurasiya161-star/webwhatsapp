# WhatsApp Campaigns (Step 29)

Meta-approved template को चुने हुए, **opt-in किए हुए** contacts तक धीरे-धीरे (rate-limited queue) भेजना —
delivery / read / failed / replied report के साथ।

```
Draft ──schedule──▶ Scheduled ──(समय आया / Send now)──▶ Running ──(pending खत्म)──▶ Completed
   ▲                    │  ▲                          │  ▲
   └──── Back to draft ─┘  └──────── Resume ── Paused ◀┘  │   (manual या auto-pause: spam limit, template paused …)
                                                          └── Cancel → बचे pending = "Left out (canceled)"

campaigns:run (हर मिनट)
  launch: template / number जाँच → audience snapshot (eligible = pending, बाकी = skipped + कारण)
  tick:   min(rate_per_minute, number की 24h limit में बचा) pending उठाओ → हर contact फिर जाँचो
          → template message बनाओ (campaign_id) → SendWhatsAppMessage job (मिनट में फैलाकर)
Meta webhook statuses ─▶ CampaignTracker → recipient status + report counters (+ auto-pause)
```

## Requirements
| # | क्या | कैसे |
|---|---|---|
| 1 | Contact list चुनना | नई **Contact lists** (`/contacts/lists`) — बनाओ, contacts जोड़ो / हटाओ; campaign में "Send to" / "Leave out" lists |
| 2 | Audience filters | source, country, owner, lead status, "chatted in last N days", added between — live preview (eligible + हर कारण की गिनती) |
| 3 | Approved template | सिर्फ़ `APPROVED` (save, schedule, resume और हर batch पर फिर जाँच); number के WABA का ही; variables में `{{contact.first_name}}` आदि |
| 4 | Schedule | "Send now" या तारीख-समय (60 दिन तक); scheduler हर मिनट शुरू करता है |
| 5 | Pause / Resume | Pause पर नया कुछ queue नहीं; Resume वहीं से। "Back to draft" (शुरू न हुई हो), Cancel |
| 6 | Sending queue | `rate_per_minute` (10–1000) + हर message अलग queue job, मिनट में बराबर फैला; DB row-lock से कोई recipient दो बार नहीं |
| 7 | Reports | Sent / Delivered / Read / Replied / Failed / Left out — **सिर्फ़ Meta के webhook statuses से**; error codes का सार; recipient-wise list |
| 8 | Rate limits + API errors | नीचे देखें |
| 9 | Opt-in / opt-out | List पर "WhatsApp opt-in" (consent checkbox ज़रूरी, activity log) / opt-out; STOP / START (Step 28) अपने-आप |
| 10 | Unsubscribed को बाहर | snapshot पर **और** भेजने से ठीक पहले फिर — बीच में STOP किया तो नहीं जाता |

## Eligibility (WhatsApp Business Messaging Policy)
Campaign = business-initiated message → सिर्फ़ ये जाते हैं; बाकी "Left out" (कारण सहित, कभी message नहीं):

| कारण | नियम |
|---|---|
| `unsubscribed` | opted out (STOP / list से / खुद) |
| `no_opt_in` | opt-in दर्ज नहीं — WhatsApp पहले opt-in माँगता है |
| `invalid_phone` | E.164 नहीं |
| `stopped_marketing` | Meta error 131050: customer ने WhatsApp में आपके marketing messages बंद किए → `contacts.marketing_opted_out_at` (MARKETING templates पर) |
| `us_marketing_paused` | Meta अभी US (+1) numbers पर marketing templates deliver नहीं करता (country US, या +1 और देश पता नहीं) |
| `recently_messaged` | पिछले 24 घंटे में किसी campaign का MARKETING message मिला (frequency cap — Meta per-user marketing limits / spam reports से बचाव) |

Utility / authentication templates पर सिर्फ़ पहले तीन नियम।
Opted-out contact को list से opt-in **नहीं** किया जा सकता — customer खुद START भेजे।

## Rate limits और API errors
- **Messaging limit (Meta):** number का `messaging_limit_tier` (TIER_250 / 1K / 10K / 100K / unlimited) — 24 घंटे में
  template पाने वाले unique contacts; बचा हुआ ही भेजा जाता है, बाकी limit खुलने पर अपने-आप। Tier पता नहीं → 250 मानते हैं।
- **Throughput:** campaign की `rate_per_minute`; Meta 130429 / 80007 / 131056 जैसे rate errors → `SendWhatsAppMessage`
  backoff (15s, 60s, 300s) से retry, फिर failed।
- **Auto-pause** (आगे भेजना number / account को नुकसान पहुँचाता): 131048 spam rate limit, 368 / 131031 account
  restricted / locked, 132015 / 132016 template paused / disabled, 132001 template नहीं मिला, auth errors (reconnect),
  20+ में से आधे failed। Number quality RED पर marketing campaign शुरू / resume नहीं।
- 131049 (per-user marketing limit) → उस contact पर failed (retry नहीं)। 131050 → ऊपर।
- Number disconnected / account restricted / Meta config नहीं → शुरू नहीं होती, साफ़ कारण (कोई fake success नहीं)।
- Media-header templates (image / video / document) अभी campaigns में नहीं — UI साफ़ बताता है।

## Permissions
| | Owner | Admin | Manager | Agent |
|---|---|---|---|---|
| `campaigns.view` report | ✓ | ✓ | ✓ | — |
| `campaigns.create` draft / edit / delete | ✓ | ✓ | ✓ | — |
| `campaigns.send` schedule / pause / resume / cancel | ✓ | ✓ | ✓ | — |
| Contact lists: `contacts.view` देखना, `contacts.update` बदलना / opt-in | role के हिसाब से |

हर action audit log में।

## Database
- नई: `contact_lists`, `contact_list_members` (static lists — पहले contacts को group करने का तरीका नहीं था)।
- `contacts.marketing_opted_out_at` (131050 — पूरा opt-out नहीं, सिर्फ़ marketing)।
- `campaigns` + template_id / category, rate_per_minute, pause_reason, paused_at, canceled_at, skipped_count, updated_by।
- `campaign_recipients` + skip_reason, error_message, replied_at; status में `queued` जोड़ा।
- `campaigns`, `campaign_recipients`, `messages.campaign_id` पहले से थे (Step 3)।

## API
| Method | Path |
|---|---|
| GET | `/api/v1/campaigns?status=` · `/campaigns/options` · `/campaigns/{id}` · `/campaigns/{id}/recipients?status=` |
| POST | `/campaigns/preview` · `/campaigns` · `/campaigns/{id}/schedule {send_at?}` · `/unschedule` · `/pause` · `/resume` · `/cancel` |
| PUT / DELETE | `/campaigns/{id}` |
| … | `/contact-lists` (+ `/{id}/members`, `/{id}/opt-in {status, consent}`) |

## चलाना
```
php artisan queue:work      # messages Meta को
php artisan schedule:work   # campaigns:run हर मिनट (production: cron)
```

Sources (Meta नियम, Dec 2026 में जाँचे): third-party summaries — Meta की अपनी docs से भी मिलाएँ:
[WhatsApp API updates 2026](https://blog.getmanifest.ai/whatsapp-business-api-updates-2026/),
[Messaging limits](https://adnovamarketing.com/en/blog/whatsapp-api-messaging-limits/),
[Templates, opt-in, 24h window](https://rapidxai.com/guides/whatsapp-message-templates-and-opt-in/)।
