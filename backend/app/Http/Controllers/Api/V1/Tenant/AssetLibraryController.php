<?php

namespace App\Http\Controllers\Api\V1\Tenant;

use App\Http\Controllers\Controller;
use App\Models\AssetSource;
use App\Models\LibraryAsset;
use App\Models\TenantAsset;
use App\Models\User;
use App\Services\Assets\AssetFiles;
use App\Services\Assets\StockLibrary;
use App\Support\Audit;
use App\Support\Tenancy\CurrentTenant;
use App\Support\Tenancy\TenantPermissions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Free assets + templates library (Step 32) — workspace side।
 *
 * Permissions: assets.view (देखना) · assets.upload (upload / stock save / design save) · assets.manage (approve / disable / delete)
 *
 *  GET    /assets/library                        sources (license + verification) + platform templates / fonts / images
 *  GET    /assets/library/{asset}/file           admin-uploaded library image
 *  GET    /assets/stock/search?source=&q=&type=&page=
 *  POST   /assets/stock                          {source, id} → workspace library में save
 *  GET    /assets/mine?status=&type=&search=
 *  POST   /assets/mine                           upload (license + rights confirmation ज़रूरी)
 *  POST   /assets/mine/designs                   template से बना design (PNG)
 *  PATCH  /assets/mine/{asset}
 *  POST   /assets/mine/{asset}/approve | /disable
 *  DELETE /assets/mine/{asset}
 *  GET    /assets/mine/{asset}/file
 */
class AssetLibraryController extends Controller
{
    public function __construct(private AssetFiles $files) {}

    /** Per-request services — controller instance reuse होने पर भी पुराने user का permission cache न रहे */
    private function perms(): TenantPermissions
    {
        return app(TenantPermissions::class);
    }

    private function tenant(): CurrentTenant
    {
        return app(CurrentTenant::class);
    }

    public function library(Request $request): JsonResponse
    {
        $this->authorize($request->user(), 'assets.view');

        $sources = AssetSource::query()->orderBy('id')->get();
        $assets = LibraryAsset::query()->visibleToTenants()->with('source')->orderBy('type')->orderBy('id')->get();

        return response()->json([
            'sources' => $sources->map(fn (AssetSource $s) => $this->sourceResource($s))->values(),
            'templates' => $assets->filter->isTemplate()->map(fn (LibraryAsset $a) => $this->libraryResource($a))->values(),
            'fonts' => $assets->where('type', 'font')->map(fn (LibraryAsset $a) => $this->libraryResource($a))->values(),
            'images' => $assets->whereIn('type', ['image', 'illustration'])->map(fn (LibraryAsset $a) => $this->libraryResource($a))->values(),
            'can' => [
                'upload' => $this->perms()->has($request->user(), 'assets.upload'),
                'manage' => $this->perms()->has($request->user(), 'assets.manage'),
            ],
        ]);
    }

    public function libraryFile(Request $request, LibraryAsset $asset): StreamedResponse
    {
        $this->authorize($request->user(), 'assets.view');
        abort_unless(LibraryAsset::query()->visibleToTenants()->whereKey($asset->id)->exists() && $asset->file_path, 404);

        return $this->stream($asset->file_path, (string) $asset->mime_type, $asset->title);
    }

    public function stockSearch(Request $request, StockLibrary $stock): JsonResponse
    {
        $this->authorize($request->user(), 'assets.view');
        $data = $request->validate([
            'source' => ['required', 'string', Rule::in(AssetSource::STOCK_KEYS)],
            'q' => ['required', 'string', 'min:2', 'max:100'],
            'type' => ['nullable', Rule::in(['image', 'illustration'])],
            'page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);
        $source = $stock->availableSource($data['source']);

        return response()->json([
            'source' => $this->sourceResource($source),
            ...$stock->search($source, $data['q'], $data['type'] ?? 'image', (int) ($data['page'] ?? 1)),
        ]);
    }

    public function stockSave(Request $request, StockLibrary $stock): JsonResponse
    {
        $user = $request->user();
        $this->authorize($user, 'assets.upload');
        $data = $request->validate([
            'source' => ['required', 'string', Rule::in(AssetSource::STOCK_KEYS)],
            'id' => ['required', 'string', 'max:40'],
        ]);
        $source = $stock->availableSource($data['source']);
        $asset = $stock->save($user, $this->tenant()->id(), $source, $data['id']);

        if ($asset->wasRecentlyCreated) {
            Audit::record($request, 'assets.stock_saved', $asset, $this->tenant()->id(), null, ['source' => $source->key, 'source_asset_id' => $asset->source_asset_id]);
        }

        return response()->json([
            'message' => $asset->wasRecentlyCreated ? 'Saved to your library.' : 'Already in your library.',
            'data' => $this->tenantResource($asset->load('source', 'creator'), $user),
        ], $asset->wasRecentlyCreated ? 201 : 200);
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->authorize($user, 'assets.view');
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(['pending', 'approved', 'disabled'])],
            'type' => ['nullable', Rule::in(['image', 'illustration', 'design'])],
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $assets = $this->visibleQuery($user)
            ->with('source', 'creator')
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($filters['type'] ?? null, fn ($q, $t) => $q->where('type', $t))
            ->when($filters['search'] ?? null, fn ($q, $s) => $q->where('title', 'like', '%'.addcslashes($s, '%_\\').'%'))
            ->latest('id')
            ->limit(300)
            ->get();

        $counts = $this->visibleQuery($user)->selectRaw('status, count(*) as c')->groupBy('status')->pluck('c', 'status');

        return response()->json([
            'data' => $assets->map(fn (TenantAsset $a) => $this->tenantResource($a, $user))->values(),
            'counts' => ['pending' => (int) ($counts['pending'] ?? 0), 'approved' => (int) ($counts['approved'] ?? 0), 'disabled' => (int) ($counts['disabled'] ?? 0)],
            'license_types' => collect(TenantAsset::LICENSE_TYPES)->only(['own', 'licensed', 'public_domain']),
        ]);
    }

    /** अपनी फ़ाइल upload — license + "मेरे पास अधिकार हैं" confirmation के बिना नहीं; review के बाद approved */
    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->authorize($user, 'assets.upload');
        $data = $request->validate([
            'file' => ['required', 'file', 'max:'.config('assets.upload.max_kb')],
            'title' => ['required', 'string', 'max:150'],
            'type' => ['nullable', Rule::in(['image', 'illustration'])],
            'tags' => ['nullable', 'array', 'max:10'],
            'tags.*' => ['string', 'max:30'],
            ...$this->licenseRules(),
            'confirm_rights' => ['accepted'],
        ], [
            'confirm_rights.accepted' => 'Please confirm you own this image or have permission to use it.',
        ]);

        $stored = $this->files->storeUpload($request->file('file'), AssetFiles::tenantFolder($this->tenant()->id()));
        $asset = TenantAsset::query()->create([
            ...$this->licenseFields($data),
            ...$stored,
            'tenant_id' => $this->tenant()->id(),
            'origin' => TenantAsset::ORIGIN_UPLOAD,
            'asset_source_id' => AssetSource::byKey('platform')?->id,
            'type' => $data['type'] ?? 'image',
            'title' => $data['title'],
            'tags' => array_values(array_unique($data['tags'] ?? [])),
            'rights_confirmed_at' => now(),
            'rights_confirmed_by' => $user->id,
            'status' => LibraryAsset::STATUS_PENDING,
            'created_by' => $user->id,
        ]);

        Audit::record($request, 'assets.uploaded', $asset, $this->tenant()->id(), null, ['title' => $asset->title, 'license_type' => $asset->license_type]);

        return response()->json([
            'message' => 'Uploaded. It can be used after someone with "Approve assets" permission reviews it.',
            'data' => $this->tenantResource($asset->load('source', 'creator'), $user),
        ], 201);
    }

    /** Template + workspace के अपने approved assets से बना design (browser में render हुआ PNG) */
    public function storeDesign(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->authorize($user, 'assets.upload');
        $data = $request->validate([
            'file' => ['required', 'file', 'max:'.config('assets.upload.max_kb')],
            'title' => ['required', 'string', 'max:150'],
            'template' => ['required', 'string', 'size:26'],
            'texts' => ['nullable', 'array', 'max:20'],
            'texts.*' => ['nullable', 'string', 'max:300'],
            'photo' => ['nullable', 'string', 'size:26'],
        ]);

        $template = LibraryAsset::query()->visibleToTenants()->where('ulid', $data['template'])->first();
        if (! $template || ! $template->isTemplate()) {
            throw ValidationException::withMessages(['template' => 'This template is not available.']);
        }
        $photo = null;
        if ($data['photo'] ?? null) {
            $photo = TenantAsset::query()->where('ulid', $data['photo'])->where('status', LibraryAsset::STATUS_APPROVED)->whereNotNull('file_path')->first();
            if (! $photo) {
                throw ValidationException::withMessages(['photo' => 'Only approved images from your library can be used in a design.']);
            }
        }

        $stored = $this->files->storeUpload($request->file('file'), AssetFiles::tenantFolder($this->tenant()->id()));
        $credits = array_values(array_filter([
            $photo?->attribution_text,
            $photo ? "{$photo->title} — {$photo->license_name}" : null,
        ]));

        $asset = TenantAsset::query()->create([
            ...$stored,
            'tenant_id' => $this->tenant()->id(),
            'origin' => TenantAsset::ORIGIN_DESIGN,
            'asset_source_id' => $template->asset_source_id,
            'library_asset_id' => $template->id,
            'type' => 'design',
            'title' => $data['title'],
            'source_url' => $template->source_url,
            'license_type' => 'platform_template',
            'license_name' => $template->license_name,
            'license_url' => $template->license_url,
            'attribution_text' => $credits ? implode(' · ', array_unique($credits)) : null,
            'content' => [
                'template' => $template->ulid,
                'texts' => collect($data['texts'] ?? [])->map(fn ($v) => (string) $v)->all(),
                'photo' => $photo?->ulid,
                'components' => array_values(array_filter([
                    ['title' => $template->title, 'license' => $template->license_name, 'source_url' => $template->source_url],
                    $photo ? ['title' => $photo->title, 'license' => $photo->license_name, 'source_url' => $photo->source_url, 'author' => $photo->author_name] : null,
                ])),
            ],
            'status' => LibraryAsset::STATUS_APPROVED,
            'reviewed_at' => now(),
            'created_by' => $user->id,
        ]);

        Audit::record($request, 'assets.design_saved', $asset, $this->tenant()->id(), null, ['template' => $template->ulid]);

        return response()->json(['message' => 'Design saved to your library.', 'data' => $this->tenantResource($asset->load('source', 'creator'), $user)], 201);
    }

    public function update(Request $request, TenantAsset $asset): JsonResponse
    {
        $user = $request->user();
        $this->authorizeEdit($user, $asset);
        $data = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'max:150'],
            'tags' => ['sometimes', 'nullable', 'array', 'max:10'],
            'tags.*' => ['string', 'max:30'],
            ...($asset->origin === TenantAsset::ORIGIN_UPLOAD ? array_map(fn ($r) => ['sometimes', ...$r], $this->licenseRules()) : []),
        ]);

        $old = $asset->only(['title', 'license_type', 'license_name', 'license_url', 'source_url']);
        $fill = collect($data)->only(['title', 'tags'])->all();
        if ($asset->origin === TenantAsset::ORIGIN_UPLOAD && isset($data['license_type'])) {
            $fill = [...$fill, ...$this->licenseFields([...$asset->only(['license_name', 'license_url', 'source_url', 'author_name', 'author_url']), ...$data])];
            // License बदली → दोबारा review
            if ($asset->status === LibraryAsset::STATUS_APPROVED && ! $this->perms()->has($user, 'assets.manage')) {
                $fill['status'] = LibraryAsset::STATUS_PENDING;
            }
        }
        $asset->fill($fill)->save();

        Audit::record($request, 'assets.updated', $asset, $this->tenant()->id(), $old, $asset->only(array_keys($old)));

        return response()->json(['message' => 'Asset updated.', 'data' => $this->tenantResource($asset->load('source', 'creator'), $user)]);
    }

    public function approve(Request $request, TenantAsset $asset): JsonResponse
    {
        $user = $request->user();
        $this->authorize($user, 'assets.manage');
        if ($asset->origin === TenantAsset::ORIGIN_UPLOAD && (! $asset->rights_confirmed_at || blank($asset->license_name))) {
            throw ValidationException::withMessages(['asset' => 'This upload has no license or rights confirmation and cannot be approved.']);
        }
        $old = ['status' => $asset->status];
        $asset->forceFill(['status' => LibraryAsset::STATUS_APPROVED, 'status_reason' => null, 'reviewed_by' => $user->id, 'reviewed_at' => now()])->save();
        Audit::record($request, 'assets.approved', $asset, $this->tenant()->id(), $old, ['status' => $asset->status]);

        return response()->json(['message' => 'Asset approved.', 'data' => $this->tenantResource($asset->load('source', 'creator'), $user)]);
    }

    public function disable(Request $request, TenantAsset $asset): JsonResponse
    {
        $user = $request->user();
        $this->authorize($user, 'assets.manage');
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        $old = ['status' => $asset->status];
        $asset->forceFill(['status' => LibraryAsset::STATUS_DISABLED, 'status_reason' => $data['reason'], 'reviewed_by' => $user->id, 'reviewed_at' => now()])->save();
        Audit::record($request, 'assets.disabled', $asset, $this->tenant()->id(), $old, ['status' => $asset->status, 'reason' => $data['reason']]);

        return response()->json(['message' => 'Asset disabled.', 'data' => $this->tenantResource($asset->load('source', 'creator'), $user)]);
    }

    public function destroy(Request $request, TenantAsset $asset): JsonResponse
    {
        $user = $request->user();
        $own = $asset->created_by === $user->id && $asset->status === LibraryAsset::STATUS_PENDING;
        abort_unless($this->perms()->has($user, 'assets.manage') || ($own && $this->perms()->has($user, 'assets.upload')), 403, 'You do not have permission to delete this asset.');

        $this->files->delete($asset->file_path);
        Audit::record($request, 'assets.deleted', $asset, $this->tenant()->id(), ['title' => $asset->title, 'origin' => $asset->origin], null);
        $asset->delete();

        return response()->json(['message' => 'Asset deleted.']);
    }

    public function file(Request $request, TenantAsset $asset): StreamedResponse
    {
        $user = $request->user();
        $this->authorize($user, 'assets.view');
        abort_unless($this->visibleQuery($user)->whereKey($asset->id)->exists() && $asset->file_path, 404);

        return $this->stream($asset->file_path, (string) $asset->mime_type, $asset->title);
    }

    // ───────────────────────── helpers ─────────────────────────

    private function authorize(User $user, string $permission): void
    {
        abort_unless($this->perms()->has($user, $permission), 403, 'You do not have permission to do this.');
    }

    private function authorizeEdit(User $user, TenantAsset $asset): void
    {
        $own = $asset->created_by === $user->id && $this->perms()->has($user, 'assets.upload');
        abort_unless($own || $this->perms()->has($user, 'assets.manage'), 403, 'You do not have permission to edit this asset.');
    }

    /** Approved सब देखें; pending / disabled सिर्फ़ managers और अपलोड करने वाला */
    private function visibleQuery(User $user): Builder
    {
        $query = TenantAsset::query();
        if (! $this->perms()->has($user, 'assets.manage')) {
            $query->where(fn ($q) => $q->where('status', LibraryAsset::STATUS_APPROVED)->orWhere('created_by', $user->id));
        }

        return $query;
    }

    /** @return array<string, list<mixed>> */
    private function licenseRules(): array
    {
        return [
            'license_type' => ['required', Rule::in(['own', 'licensed', 'public_domain'])],
            'license_name' => ['nullable', 'required_unless:license_type,own', 'string', 'max:150'],
            'license_url' => ['nullable', 'required_if:license_type,public_domain', 'url:http,https', 'max:1000'],
            'source_url' => ['nullable', 'required_unless:license_type,own', 'url:http,https', 'max:1000'],
            'author_name' => ['nullable', 'string', 'max:150'],
            'author_url' => ['nullable', 'url:http,https', 'max:1000'],
        ];
    }

    /** @return array<string, mixed> */
    private function licenseFields(array $data): array
    {
        $own = $data['license_type'] === 'own';

        return [
            'license_type' => $data['license_type'],
            'license_name' => $own ? 'Own work — copyright of this workspace' : $data['license_name'],
            'license_url' => $own ? null : ($data['license_url'] ?? null),
            'source_url' => $own ? null : ($data['source_url'] ?? null),
            'author_name' => $data['author_name'] ?? null,
            'author_url' => $data['author_url'] ?? null,
        ];
    }

    private function stream(string $path, string $mime, string $title): StreamedResponse
    {
        $disk = Storage::disk(config('assets.disk'));
        abort_unless($disk->exists($path), 404, 'This file is not available.');

        return $disk->response($path, Str::slug($title).'.'.pathinfo($path, PATHINFO_EXTENSION), [
            'Content-Type' => $mime ?: 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=3600',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ], 'inline');
    }

    /** @return array<string, mixed> */
    public static function sourceResource(AssetSource $s): array
    {
        return [
            'key' => $s->key,
            'name' => $s->name,
            'kind' => $s->kind,
            'asset_types' => $s->asset_types,
            'website_url' => $s->website_url,
            'license_name' => $s->license_name,
            'license_url' => $s->license_url,
            'license_summary' => $s->license_summary,
            'commercial_use' => $s->commercial_use,
            'attribution_required' => $s->attribution_required,
            'restrictions' => $s->restrictions ?? [],
            'api_rules' => $s->api_rules ?? [],
            'storage_mode' => $s->storage_mode,
            'license_verified_at' => $s->license_verified_at?->toIso8601String(),
            'api_terms_verified_at' => $s->api_terms_verified_at?->toIso8601String(),
            'verified' => $s->isVerified(),
            'available' => $s->isAvailable(),
        ];
    }

    /** @return array<string, mixed> */
    public static function libraryResource(LibraryAsset $a): array
    {
        return [
            'id' => $a->ulid,
            'type' => $a->type,
            'title' => $a->title,
            'description' => $a->description,
            'tags' => $a->tags ?? [],
            'source' => $a->source?->key,
            'source_name' => $a->source?->name,
            'source_url' => $a->source_url,
            'author_name' => $a->author_name,
            'author_url' => $a->author_url,
            'license_name' => $a->license_name,
            'license_url' => $a->license_url,
            'attribution_text' => $a->attribution_text,
            'commercial_use' => $a->commercial_use,
            'width' => $a->width,
            'height' => $a->height,
            'has_file' => (bool) $a->file_path,
            'content' => $a->content,
            'status' => $a->status,
            'status_reason' => $a->status_reason,
            'reviewed_at' => $a->reviewed_at?->toIso8601String(),
            'created_at' => $a->created_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function tenantResource(TenantAsset $a, User $user): array
    {
        $manage = $this->perms()->has($user, 'assets.manage');
        $own = $a->created_by === $user->id;

        return [
            'id' => $a->ulid,
            'origin' => $a->origin,
            'type' => $a->type,
            'title' => $a->title,
            'tags' => $a->tags ?? [],
            'source' => $a->source?->key,
            'source_name' => $a->source?->name,
            'source_url' => $a->source_url,
            'source_asset_id' => $a->source_asset_id,
            'author_name' => $a->author_name,
            'author_url' => $a->author_url,
            'license_type' => $a->license_type,
            'license_name' => $a->license_name,
            'license_url' => $a->license_url,
            'attribution_text' => $a->attribution_text,
            'rights_confirmed_at' => $a->rights_confirmed_at?->toIso8601String(),
            'has_file' => (bool) $a->file_path,
            'external_url' => $a->external_url,
            'thumbnail_url' => $a->thumbnail_url,
            'mime_type' => $a->mime_type,
            'file_size' => $a->file_size,
            'width' => $a->width,
            'height' => $a->height,
            'content' => $a->content,
            'status' => $a->status,
            'status_reason' => $a->status_reason,
            'reviewed_at' => $a->reviewed_at?->toIso8601String(),
            'created_by' => $a->creator?->name,
            'created_at' => $a->created_at?->toIso8601String(),
            'can' => [
                'edit' => $manage || ($own && $this->perms()->has($user, 'assets.upload')),
                'approve' => $manage && $a->status !== LibraryAsset::STATUS_APPROVED,
                'disable' => $manage && $a->status !== LibraryAsset::STATUS_DISABLED,
                'delete' => $manage || ($own && $a->status === LibraryAsset::STATUS_PENDING && $this->perms()->has($user, 'assets.upload')),
            ],
        ];
    }
}
