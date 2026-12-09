<?php

namespace App\Services\WhatsApp\Events;

/** Template approve / reject / pause / disable / category या quality बदली */
final readonly class TemplateStatusChanged implements WebhookEvent
{
    /** @param  array<string, mixed>  $raw */
    public function __construct(
        public string $wabaIdValue,
        public string $field,
        public ?string $providerTemplateId,
        public ?string $name,
        public ?string $language,
        public ?string $status,
        public ?string $category,
        public ?string $qualityScore,
        public ?string $reason,
        public int $timestamp,
        public array $raw,
    ) {}

    public function type(): string
    {
        return 'template';
    }

    public function dedupeKey(): string
    {
        return 'tpl:'.$this->field.':'.($this->providerTemplateId ?? $this->name).':'.($this->status ?? $this->category ?? $this->qualityScore).':'.$this->timestamp;
    }

    public function phoneNumberId(): ?string
    {
        return null;
    }

    public function wabaId(): ?string
    {
        return $this->wabaIdValue;
    }
}
