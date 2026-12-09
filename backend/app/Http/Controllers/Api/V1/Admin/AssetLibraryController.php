<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Api\V1\Tenant\AssetLibraryController as TenantAssets;
use App\Http\Controllers\Controller;
use App\Models\AssetSource;
use App\Models\LibraryAsset;
use App\Services\Assets\AssetFiles;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Super admin — asset sources (license verification + enable) और platform library (approve / disable)।
 *
 *  GET    /admin/asset-sources
 *  PATCH  /admin/asset-sources/{source}          {action: verify_license|verify_api_terms|unverify|enable|disable, notes}
 *  GET    /admin/library-assets?status=&type=&search=
 *  POST   /admin/library-assets                  image upload + source URL + license (pending तक approve न हो)
 *  POST   /admin/library-assets/{asset}/approve | /disable
 *  DELETE /admin/library-assets/{asset}          सिर्फ़ uploaded images (seeded fonts / templates → disable)
 *  GET    /admin/library-assets/{asset}/file
 */
class AssetLibraryController extends Controller
{
    public function __construct(private AssetFiles $files) {}

    public function sources(): JsonResponse
    {
        $counts = LibraryAsset::query()->selectRaw('asset_source_id, status, count(*) as c')->groupBy('asset_source_id', 'status')->get()
            ->groupBy('asset_source_id');

        return response()->json([
            'data' => AssetSource::query()->with('verifier:id,name')->orderBy('id')->get()->map(fn (AssetSource $s) => [
                ...TenantAssets::sourceResource($s),
                'is_enabled' => $s->is_enabled,
                'configured' => $s->isConfigured(),
                'blockers' => $s->enableBlockers(),
                'verification_notes' => $s->verification_notes,
                'verified_by' => $s->verifier?->name,
                'env_key' => $s->isStockApi() ? Str::upper($s->key === 'unsplash' ? 'UNSPLASH_ACCESS_KEY' : $s->key.'_API_KEY') : null,
                'assets' => collect($counts->get($s->id, []))->mapWithKeys(fn ($r) => [$r->status => (int) $r->c]),
            ])->values(),
        ]);
    }

    public function updateSource(Request $request, AssetSource $source): JsonResponse
    {
        $data = $request->validate([
            'action' => ['required', Rule::in(['verify_license', 'verify_api_terms', 'unverify', 'enable', 'disable'])],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        $action = $data['action'];
        $old = $source->only(['is_enabled', 'license_verified_at', 'api_terms_verified_at', 'verification_notes']);

        if (in_array($action, ['verify_license', 'verify_api_terms'], true)) {
            // Verification का सबूत: कौन-सा official page, कब पढ़ा
            if (! preg_match('~https?://\S+~', (string) ($data['notes'] ?? ''))) {
                throw ValidationException::withMessages(['notes' => 'Add the official page URL(s) you read and what they say. Verification is recorded with your name.']);
            }
            if ($action === 'verify_api_terms' && ! $source->isStockApi()) {
                throw ValidationException::withMessages(['action' => 'This source has no API terms to verify.']);
            }
            $source->forceFill([
                $action === 'verify_license' ? 'license_verified_at' : 'api_terms_verified_at' => now(),
                'verified_by' => $request->user()->id,
                'verification_notes' => trim($data['notes']),
            ]);
        } elseif ($action === 'unverify') {
            $source->forceFill(['license_verified_at' => null, 'api_terms_verified_at' => null, 'is_enabled' => false, 'verified_by' => $request->user()->id, 'verification_notes' => $data['notes'] ?? $source->verification_notes]);
        } elseif ($action === 'enable') {
            if ($blockers = $source->enableBlockers()) {
                throw ValidationException::withMessages(['action' => 'Cannot enable: '.implode(', ', $blockers).'.']);
            }
            $source->is_enabled = true;
        } else {
            $source->is_enabled = false;
        }
        $source->save();

        Audit::record($request, 'admin.asset_source.'.$action, $source, null, $this->auditable($old), $this->auditable($source->only(array_keys($old))));

        return response()->json(['message' => 'Source updated.', 'data' => [...TenantAssets::sourceResource($source), 'is_enabled' => $source->is_enabled, 'blockers' => $source->enableBlockers()]]);
    }

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(['pending', 'approved', 'disabled'])],
            'type' => ['nullable', Rule::in(LibraryAsset::TYPES)],
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $assets = LibraryAsset::query()->with('source', 'reviewer:id,name')
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($filters['type'] ?? null, fn ($q, $t) => $q->where('type', $t))
            ->when($filters['search'] ?? null, fn ($q, $s) => $q->where('title', 'like', '%'.addcslashes($s, '%_\\').'%'))
            ->orderByRaw("case status when 'pending' then 0 when 'approved' then 1 else 2 end")->latest('id')
            ->limit(500)->get();

        return response()->json([
            'data' => $assets->map(fn (LibraryAsset $a) => [...TenantAssets::libraryResource($a), 'reviewed_by' => $a->reviewer?->name])->values(),
            'counts' => LibraryAsset::query()->selectRaw('status, count(*) as c')->groupBy('status')->pluck('c', 'status'),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'file' => ['required', 'file', 'max:'.config('assets.upload.max_kb')],
            'type' => ['required', Rule::in(['image', 'illustration'])],
            'title' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:500'],
            'tags' => ['nullable', 'array', 'max:10'],
            'tags.*' => ['string', 'max:30'],
            'source_url' => ['required', 'url:http,https', 'max:1000'],
            'author_name' => ['nullable', 'string', 'max:150'],
            'author_url' => ['nullable', 'url:http,https', 'max:1000'],
            'license_name' => ['required', 'string', 'max:150'],
            'license_url' => ['required', 'url:http,https', 'max:1000'],
            'attribution_text' => ['nullable', 'string', 'max:300'],
            'confirm_license' => ['accepted'],
        ], [
            'confirm_license.accepted' => 'Confirm you checked the license on the source page allows commercial use and redistribution in this library.',
        ]);

        $stored = $this->files->storeUpload($request->file('file'), 'library');
        $asset = LibraryAsset::query()->create([
            ...collect($data)->except(['file', 'confirm_license'])->all(),
            ...$stored,
            'asset_source_id' => AssetSource::byKey('platform')->id,
            'commercial_use' => true,
            'status' => LibraryAsset::STATUS_PENDING,
            'created_by' => $request->user()->id,
        ]);
        Audit::record($request, 'admin.library_asset.created', $asset, null, null, ['title' => $asset->title, 'license' => $asset->license_name, 'source_url' => $asset->source_url]);

        return response()->json(['message' => 'Uploaded. Approve it to publish it to all workspaces.', 'data' => TenantAssets::libraryResource($asset->load('source'))], 201);
    }

    public function approve(Request $request, LibraryAsset $asset): JsonResponse
    {
        if (blank($asset->source_url) || blank($asset->license_name) || blank($asset->license_url)) {
            throw ValidationException::withMessages(['asset' => 'This asset has no source URL or license and cannot be approved.']);
        }
        $old = ['status' => $asset->status];
        $asset->forceFill(['status' => LibraryAsset::STATUS_APPROVED, 'status_reason' => null, 'reviewed_by' => $request->user()->id, 'reviewed_at' => now()])->save();
        Audit::record($request, 'admin.library_asset.approved', $asset, null, $old, ['status' => $asset->status]);

        return response()->json(['message' => 'Asset approved.', 'data' => TenantAssets::libraryResource($asset->load('source'))]);
    }

    public function disable(Request $request, LibraryAsset $asset): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        $old = ['status' => $asset->status];
        $asset->forceFill(['status' => LibraryAsset::STATUS_DISABLED, 'status_reason' => $data['reason'], 'reviewed_by' => $request->user()->id, 'reviewed_at' => now()])->save();
        Audit::record($request, 'admin.library_asset.disabled', $asset, null, $old, ['status' => $asset->status, 'reason' => $data['reason']]);

        return response()->json(['message' => 'Asset disabled.', 'data' => TenantAssets::libraryResource($asset->load('source'))]);
    }

    public function destroy(Request $request, LibraryAsset $asset): JsonResponse
    {
        if (! $asset->file_path) {
            throw ValidationException::withMessages(['asset' => 'Built-in fonts and templates cannot be deleted. Disable them instead.']);
        }
        $this->files->delete($asset->file_path);
        Audit::record($request, 'admin.library_asset.deleted', $asset, null, ['title' => $asset->title, 'source_url' => $asset->source_url], null);
        $asset->delete();

        return response()->json(['message' => 'Asset deleted.']);
    }

    public function file(LibraryAsset $asset): StreamedResponse
    {
        $disk = Storage::disk(config('assets.disk'));
        abort_unless($asset->file_path && $disk->exists($asset->file_path), 404);

        return $disk->response($asset->file_path, Str::slug($asset->title).'.'.pathinfo($asset->file_path, PATHINFO_EXTENSION), [
            'Content-Type' => (string) $asset->mime_type,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ], 'inline');
    }

    /** @return array<string, mixed> */
    private function auditable(array $values): array
    {
        return collect($values)->map(fn ($v) => $v instanceof \DateTimeInterface ? $v->format(DATE_ATOM) : $v)->all();
    }
}
