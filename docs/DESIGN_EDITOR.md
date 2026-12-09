# Image Template Editor (Step 33)

Page: **`/designs`** (sidebar → Design editor). Each design opens at `/designs/{id}`.

A beginner-friendly editor for social posts, banners and WhatsApp promos. It is built on the Step 32
Asset Library (see [ASSET_LIBRARY.md](ASSET_LIBRARY.md)): its templates, fonts and approved images
are the editor's raw materials, and its license rules still apply.

## Features

| Requirement | How it works |
| --- | --- |
| Ready-made templates | "New design" offers the 9 platform templates, grouped as WhatsApp promotions, social posts and banners. A template can also be applied from the **Templates** tool; Undo reverts it. |
| Text add and edit | **Text** tool: heading, subheading or body text. Edit in the right panel, or double-click text on the canvas. Supports multiple lines (Enter) and automatic wrapping. |
| Image upload and replace | **Images** tool lists the workspace's approved images. Select an image frame, then choose **Replace image**. **Upload image** uses the Step 32 upload form (license type and rights confirmation required). |
| Logo | **Logo** tool: upload a logo, or add an empty logo frame. Logos use "show whole picture" fit. |
| Background colour | **Background** tool: solid colour, swatches, gradients (editable start and end colours), or a background picture. |
| Font and text size | Font list = license-verified library fonts only (Google Fonts, OFL). Text size slider or number (6–600px), weight, italic, alignment, line spacing, colour. |
| Template resize | **Resize** tool: 6 presets (square, 4:5, story or Status, link banner, website header, YouTube thumbnail) or a custom size (100–4000px). "Scale content to fit" is on by default. |
| Design preview | **Preview** renders exactly what will be exported, and also shows how it looks inside a WhatsApp chat bubble (an illustration only; no message status is shown). |
| PNG and JPG export | **Export** → PNG (best quality) or JPG (smaller), at 1× or 2×. Rendered in the browser and downloaded directly. "Save PNG to My assets" stores it in the library, keeping the credits and licenses of the images used. |
| Tenant-wise storage | The `designs` table uses the tenant scope. Thumbnails are stored under `tenants/{tenant_id}/assets/designs/` on the private disk. Another workspace gets a 404 for every route. |

**Advanced features:**
- **Canvas editing:** drag to move, with snapping to the canvas centre. Resize handles (image corners keep the aspect ratio; text corners scale the font).
- **Layers:** a layer list, plus forward, backward, front and back controls.
- **Undo and redo:** up to 100 steps. Typing and slider changes merge into one undo step.
- **Keyboard shortcuts:** Ctrl+Z/Y/S/D, Delete, and arrow-key nudge (Shift moves 10px).
- **Zoom.**
- **Safety:** a warning before leaving with unsaved changes. Small screens get a tools drawer.

## Rules kept from Step 32

- Only **approved workspace images that are stored as files** can be placed. Pending, disabled, hotlinked (Unsplash) and other workspaces' images are rejected by the server.
- If an image is disabled after it was used, the design still opens. The editor warns about it, and the image is left out of exports. Saving is blocked until the image is replaced or removed.
- Fonts are limited to approved library fonts, and the server rejects anything else. No unverified fallback font is used.
- Templates are the platform's original designs.

## Data (one new table; nothing existing changed)

`designs` 🏢:
- `ulid`, `tenant_id`, `name`, `width`, `height`.
- `document` (JSON).
- `library_asset_id` (the template it started from).
- `thumbnail_path`.
- `version`, `created_by`, `updated_by`.

**Why a new table:** a `tenant_assets` row is a finished, flat image file. The editor needs an
*editable* document that can be reopened and changed, so the document lives here, and exports can
still go to `tenant_assets`.

**Document format**, validated and normalised by `App\Services\Designs\DesignDocument`. The server
keeps only known keys. Colours must be hex values, and there are at most 80 elements.

```json
{
  "width": 1080, "height": 1080,
  "background": {"type": "color|gradient", "color": "#ffffff", "from": null, "to": null, "image": null},
  "elements": [
    {"id": "t1", "type": "text", "x": 80, "y": 100, "w": 900, "text": "Big Sale", "font": "Poppins",
     "size": 72, "weight": 700, "color": "#111827", "align": "center", "italic": false, "line_height": 1.2, "opacity": 1},
    {"id": "i1", "type": "image", "x": 0, "y": 0, "w": 540, "h": 540, "asset": "<tenant asset ulid>",
     "fit": "cover|contain", "role": "photo|logo", "radius": 0, "opacity": 1},
    {"id": "s1", "type": "rect|ellipse", "x": 0, "y": 0, "w": 300, "h": 300, "color": "#22c55e", "radius": 0, "opacity": 1}
  ]
}
```

**Saving** sends a multipart form: the `document` JSON, a small JPEG `thumbnail`, and the `version`.
If someone else saved the design in the meantime, the server returns **409** instead of
overwriting their work.

## API (`/api/v1/designs`)

| Method | Path | Permission |
| --- | --- | --- |
| GET | `/designs`, `/designs/{id}`, `/designs/{id}/thumbnail`, `/designs/fonts` | `assets.view` |
| POST | `/designs` (create), `/designs/{id}` (save), `/designs/{id}/duplicate`, `/designs/{id}/assets` (export to My assets) | `assets.upload` |
| DELETE | `/designs/{id}` | the creator, or `assets.manage` |

Agents (who have `assets.view`) can open, preview and download designs, but cannot change them.
Create, delete, duplicate and export are written to the audit log.

## Setup

```powershell
cd backend
php artisan migrate
```

There are no new permissions, env keys or packages.

Tests: `backend/tests/Feature/Assets/DesignEditorTest.php`.
