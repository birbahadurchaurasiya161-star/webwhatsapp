# Lead Sources (Step 16)

Tracks where every lead comes from, so the business can see which channel brings leads and which converts them.

## Database changes (and why)

The `lead_sources` table and `leads.lead_source_id` already existed. This step extends them instead of adding new tables.

| Change | Why |
|---|---|
| `lead_sources.is_system` | Marks the 7 default sources. They cannot be deleted (dashboard widgets use their type), only renamed or deactivated. |
| Backfill: every workspace gets the 7 defaults (Website, Facebook, Instagram, WhatsApp, Google Ads, YouTube, Manual Entry); "Manual" is renamed to "Manual Entry" | All workspaces share the same starting list. Existing rows keep their ids, so leads are not touched. |
| `leads.utm_source`, `utm_medium`, `utm_campaign` (lowercased) | Ad and campaign tracking. Lowercasing makes "Facebook" and "facebook" count as one value. |
| Index `(tenant_id, lead_source_id, status)` | Fast source-wise counts and conversion report. |
| Index `(tenant_id, utm_source)` | Fast UTM filter and grouping. |
| Enum `LeadSourceType`: `google_ads`, `youtube` | Channel types for the new defaults. |

Migration: `2026_12_10_100001_add_lead_source_tracking.php`. It has a working `down()`.

## API (`/api/v1`, `tenant` middleware)

| Method | Path | Permission | Notes |
|---|---|---|---|
| GET | `/lead-sources` | `leads.view` | Active sources only, for the lead form and filters. |
| GET | `/lead-sources?all=1` | `lead_sources.manage` | Includes inactive sources and `leads_count`. |
| POST | `/lead-sources` | `lead_sources.manage` | Fields: `{name, type?}`. The name must be unique within the workspace. The slug is generated automatically. |
| PATCH | `/lead-sources/{id}` | `lead_sources.manage` | Fields: `{name?, type?, is_active?}`. A default source's type cannot be changed. The slug never changes. |
| DELETE | `/lead-sources/{id}` | `lead_sources.manage` | Only custom sources with no leads (soft-deleted leads count too). Otherwise returns 422 and suggests deactivating. |
| GET | `/lead-sources/report?from=&to=` | `reports.view` | See "Report" below. |

Lead API changes:

- `utm_source`, `utm_medium` and `utm_campaign` are accepted, returned and included in CSV export.
- New filters: `source=none`, `utm_source`, `utm_medium`, `utm_campaign`. Search also matches `utm_campaign`.
- If no source is chosen but `utm_source` is set, the matching source is filled in automatically: `fb`/`meta` → Facebook, `ig` → Instagram, `google`/`adwords` → Google Ads, `yt` → YouTube, `wa` → WhatsApp, or any source slug.
- New leads can only use **active** sources. An existing lead keeps its source after that source is deactivated.

`meta.abilities` on `GET /leads` now also includes `manage_sources` and `view_reports`.

## Permissions

- New permission `lead_sources.manage`: Owner and Admin have it; Manager and Agent do not.
- The report uses the existing `reports.view` permission: Owner, Admin and Manager.

## Report

For each source the report gives:

- `total`
- `open`
- `converted`
- `lost`
- `conversion_rate`: converted ÷ total × 100
- `converted_value`

It also includes:

- `unattributed`: leads with no source
- `totals`
- the top 10 values each for UTM source, medium and campaign

Dates follow the business timezone.

## Tenant isolation

- `TenantScope` applies to sources and leads.
- `LeadSourcePolicy` returns 404 for another workspace's source.
- `lead_source_id` must belong to the same workspace and be active (`TenantRule::exists`).
- Source names are unique per workspace only.
- The report and UTM lists only aggregate the current workspace's leads.

## UI

- **`/leads/sources`:**
  - Stat tiles.
  - Leads-by-source table with conversion badges. Each row links to the filtered lead list.
  - UTM top lists.
  - "Manage sources": add, rename, activate/deactivate, delete.
- **Lead form:** an optional "Campaign tracking (UTM)" section.
- **Lead list:**
  - "No source" filter.
  - UTM filter chips.
  - "Sources" button.
- **Lead detail:** UTM tags.

## Deploying

```
php artisan migrate
php artisan db:seed --class=PermissionSeeder
php artisan db:seed --class=RoleSeeder
```

## Tests

`tests/Feature/Leads/LeadSourceTest.php` covers:

- defaults
- custom CRUD
- protection rules
- permissions
- isolation
- UTM saving and auto-mapping
- inactive sources
- filters
- report and date range
- CSV export
