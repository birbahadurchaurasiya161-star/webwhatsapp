<?php

namespace App\Services\WhatsApp\Data;

/** Media की bytes (upload / download) */
final readonly class MediaFile
{
    public function __construct(
        public string $contents,
        public string $mimeType,
        public ?string $filename = null,
        public ?string $sha256 = null,
    ) {}

    public function size(): int
    {
        return strlen($this->contents);
    }

    public function __debugInfo(): array
    {
        return ['mimeType' => $this->mimeType, 'filename' => $this->filename, 'size' => $this->size()];
    }
}
