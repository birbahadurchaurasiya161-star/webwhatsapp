<?php

namespace App\Services\WhatsApp\Events;

/** Phone number की quality / messaging limit / display name बदली */
final readonly class NumberUpdated implements WebhookEvent
{
    /** @param  array<string, mixed>  $raw */
    public function __construct(
        public string $wabaIdValue,
        public string $field,
        public ?string $displayPhoneNumber,
        public ?string $event,            // FLAGGED, UNFLAGGED, UPGRADE, DOWNGRADE, APPROVED, REJECTED …
        public ?string $currentLimit,
        public ?string $requestedName,
        public int $timestamp,
        public array $raw,
    ) {}

    public function type(): string
    {
        return 'number';
    }

    public function dedupeKey(): string
    {
        return 'num:'.$this->field.':'.$this->displayPhoneNumber.':'.$this->event.':'.$this->timestamp;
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
