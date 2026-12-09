<?php

namespace App\Services\WhatsApp\Data;

/** नया template जो provider को approval के लिए भेजा जाएगा */
final readonly class TemplateDraft
{
    /** @param  list<array<string, mixed>>  $components */
    public function __construct(
        public string $name,
        public string $language,
        public string $category,
        public array $components,
        public bool $allowCategoryChange = false,
    ) {}
}
