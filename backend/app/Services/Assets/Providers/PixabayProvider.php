<?php

namespace App\Services\Assets\Providers;

use Illuminate\Support\Facades\Http;

/**
 * Pixabay API — https://pixabay.com/api/docs/
 * ⚠️ API docs 2026-12-09 को पढ़े नहीं जा सके (HTTP 429)। इसलिए source तब तक बंद रहता है जब तक admin
 * API terms verify न करे। फ़ाइलें workspace के अपने storage में download होती हैं (hotlink नहीं)।
 * Key query parameter में जाती है — server से ही, कभी frontend को नहीं।
 */
class PixabayProvider implements StockProvider
{
    public function key(): string
    {
        return 'pixabay';
    }

    public function search(string $query, string $type, int $page, int $perPage): array
    {
        $json = $this->get([
            'q' => mb_substr($query, 0, 100),
            'image_type' => $type === 'illustration' ? 'illustration' : 'photo',
            'page' => $page,
            'per_page' => max(3, min($perPage, 200)),
            'safesearch' => 'true',
        ]);
        $items = array_map(fn (array $h) => $this->normalize($h), $json['hits'] ?? []);
        $total = (int) ($json['totalHits'] ?? 0);

        return ['items' => $items, 'total' => $total, 'page' => $page, 'has_more' => $page * $perPage < $total];
    }

    public function find(string $id): ?array
    {
        if (! ctype_digit($id)) {
            return null;
        }
        $hit = $this->get(['id' => $id], false)['hits'][0] ?? null;

        return $hit ? $this->normalize($hit) : null;
    }

    public function registerDownload(array $item): void {}

    private function get(array $params, bool $throw = true): array
    {
        $response = Http::acceptJson()->timeout(15)
            ->get(config('assets.providers.pixabay.base_url'), ['key' => config('assets.providers.pixabay.key'), ...$params]);
        if ($throw) {
            $response->throw();
        }

        return $response->successful() ? (array) $response->json() : [];
    }

    private function normalize(array $h): array
    {
        $user = (string) ($h['user'] ?? 'Unknown');
        $isIllustration = in_array($h['type'] ?? '', ['illustration', 'vector/svg', 'vector/ai'], true);

        return [
            'id' => (string) $h['id'],
            'type' => $isIllustration ? 'illustration' : 'image',
            'title' => (string) (($h['tags'] ?? '') ?: 'Pixabay image'),
            'width' => (int) ($h['imageWidth'] ?? 0),
            'height' => (int) ($h['imageHeight'] ?? 0),
            'thumb_url' => $h['webformatURL'] ?? ($h['previewURL'] ?? null),
            'preview_url' => $h['webformatURL'] ?? null,
            'file_url' => $h['largeImageURL'] ?? ($h['webformatURL'] ?? null),
            'source_url' => (string) ($h['pageURL'] ?? ''),
            'author_name' => $user,
            'author_url' => isset($h['user_id']) ? "https://pixabay.com/users/{$user}-{$h['user_id']}/" : null,
            'attribution_text' => "Image by {$user} from Pixabay",
            'download_location' => null,
        ];
    }
}
