<?php

namespace App\Services\WhatsApp\Events;

use Carbon\CarbonImmutable;

/** हमारे भेजे message की status (sent / delivered / read / failed) + pricing */
final readonly class StatusUpdate implements WebhookEvent
{
    /**
     * @param  array<string, mixed>|null  $pricing  billable, category, pricing_model, type
     * @param  array<string, mixed>  $raw
     */
    public function __construct(
        public string $phoneNumberIdValue,
        public ?string $wabaIdValue,
        public string $providerMessageId,
        public string $status,
        public ?string $recipientId,
        public CarbonImmutable $timestamp,
        public ?string $errorCode,
        public ?string $errorTitle,
        public ?string $errorDetails,
        public ?array $pricing,
        public array $raw,
    ) {}

    public function type(): string
    {
        return 'status';
    }

    public function dedupeKey(): string
    {
        return 'status:'.$this->providerMessageId.':'.$this->status;
    }

    public function phoneNumberId(): ?string
    {
        return $this->phoneNumberIdValue;
    }

    public function wabaId(): ?string
    {
        return $this->wabaIdValue;
    }
}
