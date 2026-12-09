# Marketing Campaign Analytics (Step 31)

Page: **`/reports`** (sidebar → Reports). Permission: **`reports.view`** (owner/admin/manager by default).
API: `GET /api/v1/reports/marketing`, `GET /api/v1/reports/marketing/campaign-leads`, `GET /api/v1/reports/marketing/export?format=csv|pdf`.

## Rule: real data only — no estimates

Every number comes from this CRM's own records:

| Data | Source table |
| --- | --- |
| Leads, conversions, value | `leads` (status, value, utm_*, external_source, custom_attributes) |
| Facebook campaign / ad set / ad / form | `leads.custom_attributes.facebook` — names Meta sends with each Lead Ads lead |
| Instagram DM leads, ads that started a DM | `leads.external_source = instagram_dm`, `custom_attributes.instagram.referral`, `instagram_conversations.referral` |
| YouTube clicks → leads | `tracking_links` (platform youtube) + `tracking_link_clicks` |

**Not shown, ever** (listed on the page and in exports as "Not available"):
ad spend, impressions, reach, link clicks on ads, CTR, cost per lead, Instagram reach/impressions,
and YouTube views/watch time for an arbitrary date range. These need the Meta Marketing API /
Instagram Insights / YouTube Analytics reports, which are not connected for reports. We do not
estimate or extrapolate them. Live YouTube channel analytics stay on the `/youtube` page.

## Definitions

- **Period**: `from`–`to` in the business timezone (default last 30 days, max 366 days). Previous
  period = same length immediately before.
- **Conversion rate** (cohort): leads created in the period that are now `converted` ÷ leads created
  in the period. A lead created earlier and converted now is not counted in this period.
- **Converted value**: sum of `leads.value` for converted leads, shown in INR.
- **Click → lead rate** (YouTube): leads from tracking-link clicks ÷ clicks in the period.
- **Visibility**: users without "see all leads" only get their own/assigned leads in every number.
- **Date-wise**: daily buckets; ranges over 62 days switch to weekly buckets.

## Channel attribution order

Each lead is put in one channel, first match wins:

1. `external_source` — `facebook_lead_ads` → Facebook, `instagram_dm` → Instagram
2. `utm_source` — facebook/fb, instagram/ig, youtube/yt, google/google_ads/adwords
3. Lead source type — facebook_ads, instagram, youtube, google_ads, website, whatsapp
4. Otherwise **Other**

## Sections

1. Summary tiles (vs previous period)
2. Channel comparison — chart + table
3. Date-wise leads by channel — stacked chart or table toggle
4. Tabs: **Facebook** (paid/organic, FB/IG placement, by campaign / ad set / ad / form),
   **Instagram** (DM leads, from ads, conversations, ads table), **YouTube** (links, campaigns),
   **UTM campaigns** (click a row to list its leads, max 200), **Lead sources**.

## Exports

- **CSV**: UTF-8 with BOM (opens in Excel), every section as a block separated by blank rows,
  cells protected against formula injection. Name: `marketing-report-{from}-to-{to}.csv`.
- **PDF**: A4 landscape (barryvdh/laravel-dompdf, DejaVu Sans with font subsetting).
- Both are throttled (10/min) and logged in the audit log as `reports.marketing_exported`.
- `config/cors.php` exposes `Content-Disposition` so the browser keeps the server's filename
  (also fixes lead/contact export filenames).

## Changes

- **No database schema change.** Reports read existing tables and indexes.
- New composer package: `barryvdh/laravel-dompdf`.
- Tests: `backend/tests/Feature/Reports/MarketingReportTest.php`.
