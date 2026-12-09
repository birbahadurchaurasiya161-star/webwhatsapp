<?php

namespace App\Services\WhatsApp\Data;

final readonly class TemplateSnapshot
{
    /** @param  list<array<string, mixed>>  $components */
    public function __construct(
        public ?string $providerTemplateId,
        public string $name,
        public string $language,
        public string $category,
        public string $status,
        public ?string $qualityScore = null,
        public array $components = [],
        public ?string $rejectedReason = null,
    ) {}

    /** @return array<string, mixed> whatsapp_templates columns */
    public function toAttributes(): array
    {
        return [
            'provider_template_id' => $this->providerTemplateId,
            'name' => $this->name,
            'language' => $this->language,
            'category' => $this->category,
            'status' => $this->status,
            'quality_score' => $this->qualityScore,
            'components' => $this->components,
            'rejected_reason' => $this->rejectedReason,
        ];
    }
}
