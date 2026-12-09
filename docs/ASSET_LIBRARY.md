# Free Assets & Templates Library (Step 32)

Workspace page: **`/library`** (sidebar → Asset library). Admin page: **`/admin/library`**.

## Rule: nothing is called free or copyright-free without verification

Each source has a record in `asset_sources` that holds its license name, URL, summary, restrictions, the
API rules we follow, and **when the license and API terms were verified and by whom**. A source is
usable only when all of these are true:

1. The license is verified (`license_verified_at`).
2. For a stock API, the API terms are also verified (`api_terms_verified_at`).
3. For a stock API, its API key is set in the server `.env`.
4. A super admin has enabled it.

To verify, an admin must enter a note containing the official page URL. The note, the admin's name
and the date are saved, and the change is written to the audit log.

## Sources (checked 2026-12-09)

| Source | License (verified from) | Commercial use | Attribution | How we store | State shipped |
| --- | --- | --- | --- | --- | --- |
| Pexels | Pexels License — pexels.com/license, API docs (Guidelines) | Yes | License: no. API guidelines: link to Pexels and credit the photographer | Downloaded into the workspace's private storage | Verified, **off** until a key is set and an admin enables it |
| Unsplash | Unsplash License + API Terms + attribution guideline | Yes | Required by API Terms §9 (photographer + Unsplash links with `utm_source`/`utm_medium=referral`) | **Hotlinked** (API Terms §6); `download_location` is called on save | Verified, **off** |
| Pixabay | Pixabay Content License — license summary + terms (updated 20 Oct 2026) | Yes | Not required | Downloaded into workspace storage | License verified. **API terms NOT verified**: `pixabay.com/api/docs/` returned HTTP 429 on every attempt. It stays off until an admin reads the page and verifies it |
| Google Fonts | SIL OFL 1.1 — fonts.google.com/faq, openfontlicense.org, and each font's `METADATA.pb` in google/fonts (all 12 are `ofl/`) | Yes (including logos) | Not required. Don't sell the font files by themselves | Loaded from the Google Fonts CSS API | On |
| Lucide icons | ISC (MIT for Feather-derived icons) — lucide.dev/license + the package LICENSE | Yes | Keep the notice: downloaded SVGs include it as a comment | Bundled (`lucide-static`, lazy chunk) | On |
| Platform templates | Our own designs (9 templates) | Yes, for the workspace's own marketing | — | Layout JSON in `library_assets.content` | On |

**Deliberately not included:**
- **unDraw**: its license forbids compiling the illustrations into another library or app.
- **Openverse**: its API docs could not be verified, and every item has its own CC license.
- **Scraped or search-engine images**: copyright status is unknown.

## Data model (new tables only; nothing existing changed)

- `asset_sources` 🌐: source, license, restrictions, API rules, verification, enabled flag.
- `library_assets` 🌐: the platform library (fonts, templates, admin-uploaded images). Every row has
  `source_url`, `license_name`, `license_url` and a status of `pending`, `approved` or `disabled`.
- `tenant_assets` 🏢: each workspace's own assets (`origin`: upload, stock or design), with license,
  source and author fields, the rights confirmation (who and when), and a status. Protected by the tenant
  scope. Files are stored under `tenants/{tenant_id}/assets/` on the private disk.

The global library and workspace assets are kept in separate tables, so a missing tenant filter can
never expose one workspace's uploads to another.

## Flows

- **Stock search**: proxied by the server, and the API key never reaches the browser. Results are
  cached for 60 minutes because of rate limits (Pexels 200/hour, Unsplash demo 50/hour). Throttled to
  30 requests per minute per user. Results show the required Pexels link or Unsplash credit.
- **Save stock photo**: the server **re-reads the item from the provider**. It never trusts URLs or
  license text sent by the browser. Pexels and Pixabay files are downloaded and type-checked;
  Unsplash is hotlinked and its download event is triggered. Saved photos are approved automatically,
  because the license comes from a verified source.
- **Upload**: allowed types are JPG, PNG, WebP and GIF, up to 10 MB, checked by content. SVG is
  refused because it can run scripts. The uploader must choose the license type (own work, licensed
  with source URL, or public domain with license URL) and tick the rights confirmation. Uploads stay
  **pending** until a user with `assets.manage` approves them. Disabling requires a reason. Every action
  is audit-logged.
- **Templates**: rendered on a canvas in the browser, using the Google Fonts and an optional photo.
  Only **approved images stored in the workspace** can be used as the photo; hotlinked Unsplash images
  cannot, because their files are never re-hosted. Output is a PNG download, or a saved "design" that
  records its components (template, photo, and their licenses and credits).
- **Admin**: verifies, unverifies, enables and disables sources. Uploads images to the platform library
  (source URL and license required), and approves or disables library items. Built-in fonts and templates
  can be disabled but not deleted.

Files are served through controllers with `X-Content-Type-Options: nosniff` and `CSP: sandbox`.

## Permissions

| Permission | Owner | Admin | Manager | Agent |
| --- | --- | --- | --- | --- |
| `assets.view` (browse, use approved assets) | ✓ | ✓ | ✓ | ✓ |
| `assets.upload` (upload, save stock, save designs) | ✓ | ✓ | ✓ | |
| `assets.manage` (approve, disable, delete) | ✓ | ✓ | ✓ | |

Pending and disabled assets are visible only to managers and to the user who uploaded them.

## Setup

```powershell
cd backend
php artisan migrate
php artisan db:seed --class=PermissionSeeder
php artisan db:seed --class=RoleSeeder
php artisan db:seed --class=AssetLibrarySeeder
```

The stock API keys are optional and go only in the server `.env` (see `.env.example`):
`PEXELS_API_KEY`, `UNSPLASH_ACCESS_KEY`, `UNSPLASH_APP_NAME`, `PIXABAY_API_KEY`. After adding a key,
enable the source in `/admin/library`. Unsplash demo apps are limited to 50 requests per hour until
Unsplash approves production use.

Re-running the seeder never overrides an admin's verification, enabled state or asset status.

Tests: `backend/tests/Feature/Assets/AssetLibraryTest.php`.
