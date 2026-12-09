<?php

namespace App\Services\Assets\Providers;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * Pexels API — https://www.pexels.com/api/documentation/
 * Auth: "Authorization: <key>"। Results दिखाते समय Pexels का link + photographer credit (frontend पर)।
 */
class PexelsProvider implements StockProvider
{
    public function key(): string
    {
        return 'pexels';
    }

    public function search(string $query, string $type, int $page, int $perPage): array
    {
        $json = $this->http()->get('/search', ['query' => $query, 'page' => $page, 'per_page' => min($perPage, 80)])->throw()->json();
        $items = array_map(fn (array $p) => $this->normalize($p), $json['photos'] ?? []);

        return [
            'items' => $items,
            'total' => (int) ($json['total_results'] ?? 0),
            'page' => $page,
            'has_more' => filled($json['next_page'] ?? null),
        ];
    }

    public function find(string $id): ?array
    {
        if (! ctype_digit($id)) {
            return null;
        }
        $response = $this->http()->get('/photos/'.$id);

        return $response->successful() ? $this->normalize($response->json()) : null;
    }

    public function registerDownload(array $item): void
    {
        // Pexels को कोई download event नहीं चाहिए
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl(config('assets.providers.pexels.base_url'))
            ->withHeaders(['Authorization' => (string) config('assets.providers.pexels.key')])
            ->acceptJson()->timeout(15);
    }

    private function normalize(array $p): array
    {
        $name = (string) ($p['photographer'] ?? 'Unknown');

        return [
            'id' => (string) $p['id'],
            'type' => 'image',
            'title' => (string) (($p['alt'] ?? '') ?: 'Pexels photo '.$p['id']),
            'width' => (int) ($p['width'] ?? 0),
            'height' => (int) ($p['height'] ?? 0),
            'thumb_url' => $p['src']['medium'] ?? null,
            'preview_url' => $p['src']['large'] ?? null,
            'file_url' => $p['src']['large2x'] ?? ($p['src']['original'] ?? null),
            'source_url' => (string) ($p['url'] ?? ''),
            'author_name' => $name,
            'author_url' => $p['photographer_url'] ?? null,
            'attribution_text' => "Photo by {$name} on Pexels",
            'download_location' => null,
        ];
    }
}
