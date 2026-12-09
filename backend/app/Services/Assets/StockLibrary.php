<?php

namespace App\Services\Assets;

use App\Models\AssetSource;
use App\Models\LibraryAsset;
use App\Models\TenantAsset;
use App\Models\User;
use App\Services\Assets\Providers\PexelsProvider;
use App\Services\Assets\Providers\PixabayProvider;
use App\Services\Assets\Providers\StockProvider;
use App\Services\Assets\Providers\UnsplashProvider;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Stock search + "save to my library"।
 *
 *  - सिर्फ़ available source (verified + enabled + key) से search / save।
 *  - Save पर item provider से दोबारा पढ़ा जाता है (client का URL / license कभी नहीं)।
 *  - storage_mode: download (Pexels / Pixabay → workspace का private storage) | hotlink (Unsplash — API terms)।
 *  - License / source URL / author हर saved asset पर; status approved (license source से verified)।
 */
class StockLibrary
{
    public function __construct(private AssetFiles $files) {}

    public function provider(AssetSource $source): StockProvider
    {
        return match ($source->key) {
            'pexels' => app(PexelsProvider::class),
            'unsplash' => app(UnsplashProvider::class),
            'pixabay' => app(PixabayProvider::class),
            default => throw new HttpException(422, 'This source has no search.'),
        };
    }

    public function availableSource(string $key): AssetSource
    {
        $source = AssetSource::byKey($key);
        if (! $source || ! $source->isStockApi() || ! $source->isAvailable()) {
            throw ValidationException::withMessages(['source' => 'This source is not enabled. A platform admin must verify its license and API terms first.']);
        }

        return $source;
    }

    /** @return array{items: list<array<string, mixed>>, total: int, page: int, has_more: bool} */
    public function search(AssetSource $source, string $query, string $type, int $page): array
    {
        $cacheKey = 'assets:stock:'.$source->key.':'.md5(mb_strtolower(trim($query))."|{$type}|{$page}");

        $result = Cache::remember($cacheKey, now()->addMinutes(config('assets.search_cache_minutes')), function () use ($source, $query, $type, $page) {
            try {
                return $this->provider($source)->search($query, $type, $page, 24);
            } catch (RequestException $e) {
                $status = $e->response->status();
                throw new HttpException(502, $status === 429
                    ? "{$source->name} rate limit reached. Please try again later."
                    : "{$source->name} search failed (HTTP {$status}).");
            } catch (ConnectionException) {
                throw new HttpException(502, "Could not reach {$source->name}. Please try again.");
            }
        });

        // download_location अंदरूनी है — browser को नहीं
        $result['items'] = array_map(fn (array $i) => array_diff_key($i, ['download_location' => true]), $result['items']);

        return $result;
    }

    public function save(User $user, int $tenantId, AssetSource $source, string $id): TenantAsset
    {
        $existing = TenantAsset::query()
            ->where('asset_source_id', $source->id)->where('source_asset_id', $id)->first();
        if ($existing) {
            return $existing;
        }

        $provider = $this->provider($source);
        try {
            $item = $provider->find($id);
        } catch (ConnectionException) {
            throw new HttpException(502, "Could not reach {$source->name}. Please try again.");
        }
        if (! $item || ! $item['file_url']) {
            throw ValidationException::withMessages(['id' => "This {$source->name} item was not found."]);
        }

        $file = [];
        if ($source->storage_mode === 'download') {
            $response = Http::timeout(30)->get($item['file_url']);
            if (! $response->successful()) {
                throw new HttpException(502, "Could not download the file from {$source->name}.");
            }
            $file = $this->files->storeBytes($response->body(), AssetFiles::tenantFolder($tenantId));
        }

        $provider->registerDownload($item);

        return TenantAsset::query()->create([
            'tenant_id' => $tenantId,
            'origin' => TenantAsset::ORIGIN_STOCK,
            'asset_source_id' => $source->id,
            'type' => $item['type'],
            'title' => mb_substr($item['title'], 0, 150),
            'source_url' => $item['source_url'],
            'source_asset_id' => $item['id'],
            'author_name' => $item['author_name'],
            'author_url' => $item['author_url'],
            'license_type' => 'stock',
            'license_name' => $source->license_name,
            'license_url' => $source->license_url,
            'attribution_text' => $item['attribution_text'],
            'external_url' => $source->storage_mode === 'hotlink' ? $item['file_url'] : null,
            'thumbnail_url' => $source->storage_mode === 'hotlink' ? $item['thumb_url'] : null,
            'width' => $file['width'] ?? $item['width'],
            'height' => $file['height'] ?? $item['height'],
            'file_path' => $file['file_path'] ?? null,
            'mime_type' => $file['mime_type'] ?? null,
            'file_size' => $file['file_size'] ?? null,
            'status' => LibraryAsset::STATUS_APPROVED,
            'reviewed_at' => now(),
            'created_by' => $user->id,
        ]);
    }
}
