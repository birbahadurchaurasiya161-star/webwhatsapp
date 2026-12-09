<?php

namespace App\Http\Controllers\Api\V1\Tenant;

use App\Http\Controllers\Controller;
use App\Models\AssetSource;
use App\Models\Design;
use App\Models\LibraryAsset;
use App\Models\TenantAsset;
use App\Models\User;
use App\Services\Assets\AssetFiles;
use App\Services\Designs\DesignDocument;
use App\Support\Audit;
use App\Support\Tenancy\CurrentTenant;
use App\Support\Tenancy\TenantPermissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Image Template Editor (Step 33) — workspace के editable designs।
 *
 * Permissions: assets.view (देखना) · assets.upload (बनाना / बदलना / export) · delete: बनाने वाला या assets.manage
 *
 *  GET    /designs                       list (thumbnail के साथ)
 *  POST   /designs                       {name, document, template?}
 *  GET    /designs/{design}
 *  POST   /designs/{design}              multipart: name, document (JSON), version, thumbnail? (save)
 *  POST   /designs/{design}/duplicate
 *  DELETE /designs/{design}
 *  GET    /designs/{design}/thumbnail
 *  POST   /designs/{design}/assets       exported PNG / JPG → "My assets" (credits के साथ)
 *  GET    /designs/fonts                 editor में इस्तेमाल होने वाले fonts
 */
class DesignController extends Controller
{
    public function __construct(private DesignDocument $documents, private AssetFiles $files) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorize($request->user(), 'assets.view');
        $search = (string) ($request->validate(['search' => ['nullable', 'string', 'max:100']])['search'] ?? '');

        $designs = Design::query()->with('creator:id,name', 'updater:id,name', 'template:id,ulid,title')
            ->when($search !== '', fn ($q) => $q->where('name', 'like', '%'.addcslashes($search, '%_\\').'%'))
            ->latest('updated_at')->limit(200)->get();

        return response()->json([
            'data' => $designs->map(fn (Design $d) => $this->summary($d, $request->user()))->values(),
            'can' => ['create' => $this->perms()->has($request->user(), 'assets.upload')],
        ]);
    }

    public function fonts(Request $request): JsonResponse
    {
        $this->authorize($request->user(), 'assets.view');
        $fonts = LibraryAsset::query()->visibleToTenants()->where('type', 'font')->orderBy('title')->get()
            ->map(fn (LibraryAsset $f) => [
                'family' => $f->content['family'] ?? $f->title,
                'category' => $f->content['category'] ?? null,
                'weights' => $f->content['weights'] ?? [400, 700],
                'license_name' => $f->license_name,
                'license_url' => $f->license_url,
            ]);

        return response()->json(['data' => $fonts->values()]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->authorize($user, 'assets.upload');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'template' => ['nullable', 'string', 'size:26'],
            'document' => ['required', 'array'],
        ]);
        $document = $this->documents->validate($data['document']);

        $template = null;
        if ($data['template'] ?? null) {
            $template = LibraryAsset::query()->visibleToTenants()->where('ulid', $data['template'])->first();
            if (! $template?->isTemplate()) {
                throw ValidationException::withMessages(['template' => 'This template is not available.']);
            }
        }

        $design = Design::query()->create([
            'tenant_id' => $this->tenant()->id(),
            'name' => $data['name'],
            'width' => $document['width'],
            'height' => $document['height'],
            'document' => $document,
            'library_asset_id' => $template?->id,
            'created_by' => $user->id,
            'updated_by' => $user->id,
        ]);
        Audit::record($request, 'designs.created', $design, $this->tenant()->id(), null, ['name' => $design->name, 'template' => $template?->ulid]);

        return response()->json(['message' => 'Design created.', 'data' => $this->detail($design->fresh(), $user)], 201);
    }

    public function show(Request $request, Design $design): JsonResponse
    {
        $this->authorize($request->user(), 'assets.view');

        return response()->json(['data' => $this->detail($design, $request->user())]);
    }

    /** Save — multipart: document JSON string + optional thumbnail (JPEG) */
    public function update(Request $request, Design $design): JsonResponse
    {
        $user = $request->user();
        $this->authorize($user, 'assets.upload');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'document' => ['required', 'string', 'max:300000'],
            'version' => ['required', 'integer'],
            'thumbnail' => ['nullable', 'file', 'max:2048'],
        ]);

        // दूसरे tab / user ने बीच में save किया → overwrite नहीं
        if ((int) $data['version'] !== $design->version) {
            return response()->json([
                'message' => 'This design was changed somewhere else (another tab or teammate). Reload it to see the latest version before saving.',
                'version' => $design->version,
            ], 409);
        }

        $document = $this->documents->validate(json_decode($data['document'], true));
        $thumb = null;
        if ($request->hasFile('thumbnail')) {
            $thumb = $this->files->storeUpload($request->file('thumbnail'), AssetFiles::tenantFolder($this->tenant()->id()).'/designs')['file_path'];
            $this->files->delete($design->thumbnail_path);
        }

        $design->forceFill([
            'name' => $data['name'],
            'width' => $document['width'],
            'height' => $document['height'],
            'document' => $document,
            'thumbnail_path' => $thumb ?? $design->thumbnail_path,
            'version' => $design->version + 1,
            'updated_by' => $user->id,
        ])->save();

        return response()->json(['message' => 'Design saved.', 'data' => $this->detail($design, $user)]);
    }

    public function duplicate(Request $request, Design $design): JsonResponse
    {
        $user = $request->user();
        $this->authorize($user, 'assets.upload');
        $copy = Design::query()->create([
            ...$design->only(['tenant_id', 'width', 'height', 'document', 'library_asset_id']),
            'name' => mb_substr('Copy of '.$design->name, 0, 150),
            'created_by' => $user->id,
            'updated_by' => $user->id,
        ]);
        if ($design->thumbnail_path && Storage::disk(config('assets.disk'))->exists($design->thumbnail_path)) {
            $path = preg_replace('~[^/]+$~', $copy->ulid.'.'.pathinfo($design->thumbnail_path, PATHINFO_EXTENSION), $design->thumbnail_path);
            Storage::disk(config('assets.disk'))->copy($design->thumbnail_path, $path);
            $copy->forceFill(['thumbnail_path' => $path])->save();
        }
        Audit::record($request, 'designs.duplicated', $copy, $this->tenant()->id(), null, ['from' => $design->ulid]);

        return response()->json(['message' => 'Design duplicated.', 'data' => $this->summary($copy->fresh(['creator', 'updater', 'template']), $user)], 201);
    }

    public function destroy(Request $request, Design $design): JsonResponse
    {
        $user = $request->user();
        abort_unless($this->canDelete($user, $design), 403, 'You do not have permission to delete this design.');
        $this->files->delete($design->thumbnail_path);
        Audit::record($request, 'designs.deleted', $design, $this->tenant()->id(), ['name' => $design->name], null);
        $design->delete();

        return response()->json(['message' => 'Design deleted.']);
    }

    public function thumbnail(Request $request, Design $design): StreamedResponse
    {
        $this->authorize($request->user(), 'assets.view');
        $disk = Storage::disk(config('assets.disk'));
        abort_unless($design->thumbnail_path && $disk->exists($design->thumbnail_path), 404);

        return $disk->response($design->thumbnail_path, 'thumbnail.'.pathinfo($design->thumbnail_path, PATHINFO_EXTENSION), [
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=60',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ], 'inline');
    }

    /** Export को "My assets" में — इस्तेमाल हुए images के license / credit साथ में */
    public function exportToAssets(Request $request, Design $design): JsonResponse
    {
        $user = $request->user();
        $this->authorize($user, 'assets.upload');
        $request->validate(['file' => ['required', 'file', 'max:'.config('assets.upload.max_kb')]]);

        $used = TenantAsset::query()->whereIn('ulid', $design->assetIds())->get();
        $credits = $used->pluck('attribution_text')->filter()->unique()->values();
        $stored = $this->files->storeUpload($request->file('file'), AssetFiles::tenantFolder($this->tenant()->id()));
        $template = $design->template;

        $asset = TenantAsset::query()->create([
            ...$stored,
            'tenant_id' => $this->tenant()->id(),
            'origin' => TenantAsset::ORIGIN_DESIGN,
            'asset_source_id' => $template?->asset_source_id ?? AssetSource::byKey('platform')?->id,
            'library_asset_id' => $template?->id,
            'type' => 'design',
            'title' => $design->name,
            'source_url' => $template?->source_url,
            'license_type' => $template ? 'platform_template' : 'own',
            'license_name' => $template?->license_name ?? 'Own work — copyright of this workspace',
            'license_url' => $template?->license_url,
            'attribution_text' => $credits->isNotEmpty() ? mb_substr($credits->implode(' · '), 0, 300) : null,
            'content' => [
                'design' => $design->ulid,
                'components' => $used->map(fn (TenantAsset $a) => [
                    'title' => $a->title, 'license' => $a->license_name, 'source_url' => $a->source_url, 'author' => $a->author_name,
                ])->values()->all(),
            ],
            'status' => LibraryAsset::STATUS_APPROVED,
            'reviewed_at' => now(),
            'created_by' => $user->id,
        ]);
        Audit::record($request, 'designs.exported_to_assets', $asset, $this->tenant()->id(), null, ['design' => $design->ulid]);

        return response()->json(['message' => 'Added to My assets.', 'data' => ['id' => $asset->ulid]], 201);
    }

    // ───────────────────────── helpers ─────────────────────────

    private function perms(): TenantPermissions
    {
        return app(TenantPermissions::class);
    }

    private function tenant(): CurrentTenant
    {
        return app(CurrentTenant::class);
    }

    private function authorize(User $user, string $permission): void
    {
        abort_unless($this->perms()->has($user, $permission), 403, 'You do not have permission to do this.');
    }

    private function canDelete(User $user, Design $design): bool
    {
        return $this->perms()->has($user, 'assets.manage')
            || ($design->created_by === $user->id && $this->perms()->has($user, 'assets.upload'));
    }

    /** @return array<string, mixed> */
    private function summary(Design $d, User $user): array
    {
        return [
            'id' => $d->ulid,
            'name' => $d->name,
            'width' => $d->width,
            'height' => $d->height,
            'template' => $d->template ? ['id' => $d->template->ulid, 'title' => $d->template->title] : null,
            'has_thumbnail' => (bool) $d->thumbnail_path,
            'version' => $d->version,
            'created_by' => $d->creator?->name,
            'updated_by' => $d->updater?->name,
            'created_at' => $d->created_at?->toIso8601String(),
            'updated_at' => $d->updated_at?->toIso8601String(),
            'can' => [
                'edit' => $this->perms()->has($user, 'assets.upload'),
                'delete' => $this->canDelete($user, $d),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function detail(Design $d, User $user): array
    {
        $d->loadMissing('creator:id,name', 'updater:id,name', 'template:id,ulid,title');
        // Document में इस्तेमाल हुए images — title / license / उपलब्धता (बाद में disable हुआ हो तो)
        $assets = TenantAsset::query()->whereIn('ulid', $d->assetIds())->get()->map(fn (TenantAsset $a) => [
            'id' => $a->ulid,
            'title' => $a->title,
            'license_name' => $a->license_name,
            'attribution_text' => $a->attribution_text,
            'usable' => $a->status === LibraryAsset::STATUS_APPROVED && (bool) $a->file_path,
        ]);

        return [...$this->summary($d, $user), 'document' => $d->document, 'assets' => $assets->values()];
    }
}
