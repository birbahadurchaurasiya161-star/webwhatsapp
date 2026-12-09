<?php

namespace App\Services\Assets\Providers;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * Unsplash API — https://unsplash.com/documentation
 * API terms: image URLs hotlink करो (re-host नहीं), save/download पर download_location hit करो,
 * photographer + Unsplash को credit (utm_source=<app>&utm_medium=referral वाले links)।
 */
class UnsplashProvider implements StockProvider
{
    public function key(): string
    {
        return 'unsplash';
    }

    public function search(string $query, string $type, int $page, int $perPage): array
    {
        $json = $this->http()->get('/search/photos', [
            'query' => $query, 'page' => $page, 'per_page' => min($perPage, 30), 'content_filter' => 'high',
        ])->throw()->json();
        $items = array_map(fn (array $p) => $this->normalize($p), $json['results'] ?? []);

        return [
            'items' => $items,
            'total' => (int) ($json['total'] ?? 0),
            'page' => $page,
            'has_more' => $page < (int) ($json['total_pages'] ?? 0),
        ];
    }

    public function find(string $id): ?array
    {
        if (! preg_match('/^[A-Za-z0-9_-]{1,40}$/', $id)) {
            return null;
        }
        $response = $this->http()->get('/photos/'.$id);

        return $response->successful() ? $this->normalize($response->json()) : null;
    }

    public function registerDownload(array $item): void
    {
        $location = (string) ($item['download_location'] ?? '');
        // सिर्फ़ Unsplash के अपने API host पर (response से आया URL — फिर भी host check)
        if (str_starts_with($location, rtrim((string) config('assets.providers.unsplash.base_url'), '/').'/')) {
            $this->http()->get($location)->throw();
        }
    }

    public static function utm(?string $url): ?string
    {
        if (! $url) {
            return null;
        }
        $app = rawurlencode((string) config('assets.providers.unsplash.app_name'));

        return $url.(str_contains($url, '?') ? '&' : '?')."utm_source={$app}&utm_medium=referral";
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl(config('assets.providers.unsplash.base_url'))
            ->withHeaders([
                'Authorization' => 'Client-ID '.config('assets.providers.unsplash.key'),
                'Accept-Version' => 'v1',
            ])->acceptJson()->timeout(15);
    }

    private function normalize(array $p): array
    {
        $name = (string) ($p['user']['name'] ?? 'Unknown');

        return [
            'id' => (string) $p['id'],
            'type' => 'image',
            'title' => (string) (($p['alt_description'] ?? '') ?: ($p['description'] ?? '') ?: 'Unsplash photo'),
            'width' => (int) ($p['width'] ?? 0),
            'height' => (int) ($p['height'] ?? 0),
            'thumb_url' => $p['urls']['small'] ?? null,
            'preview_url' => $p['urls']['regular'] ?? null,
            'file_url' => $p['urls']['regular'] ?? null,
            'source_url' => self::utm($p['links']['html'] ?? null) ?? '',
            'author_name' => $name,
            'author_url' => self::utm($p['user']['links']['html'] ?? null),
            'attribution_text' => "Photo by {$name} on Unsplash",
            'download_location' => $p['links']['download_location'] ?? null,
        ];
    }
}
