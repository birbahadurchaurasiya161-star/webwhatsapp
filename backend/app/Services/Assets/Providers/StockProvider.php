<?php

namespace App\Services\Assets\Providers;

/**
 * एक free stock source (Pexels / Unsplash / Pixabay) का adapter।
 *
 * Normalized item:
 *  id, type (image|illustration), title, width, height, thumb_url, preview_url,
 *  file_url (जो फ़ाइल save / hotlink होगी), source_url (asset का page), author_name, author_url,
 *  attribution_text, download_location (सिर्फ़ Unsplash — download event के लिए; frontend को नहीं भेजा जाता)
 */
interface StockProvider
{
    public function key(): string;

    /** @return array{items: list<array<string, mixed>>, total: int, page: int, has_more: bool} */
    public function search(string $query, string $type, int $page, int $perPage): array;

    /** Provider से दोबारा पढ़ो — client की भेजी जानकारी पर भरोसा नहीं */
    public function find(string $id): ?array;

    /** Asset save / download होने पर provider को बताना (Unsplash की API terms में ज़रूरी) */
    public function registerDownload(array $item): void;
}
