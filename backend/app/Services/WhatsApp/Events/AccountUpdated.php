<?php

namespace App\Services\WhatsApp\Events;

/** WABA स्तर की घटना — restriction, ban, review, partner removed, capability (limits) बदली, security */
final readonly class AccountUpdated implements WebhookEvent
{
    /** @param  array<string, mixed>  $raw */
    public function __construct(
        public string $wabaIdValue,
        public string $field,
        public ?string $event,
        public int $timestamp,
        public array $raw,
    ) {}

    public function type(): string
    {
        return 'account';
    }

    public function dedupeKey(): string
    {
        return 'acct:'.$this->wabaIdValue.':'.$this->field.':'.$this->event.':'.$this->timestamp.':'.substr(md5((string) json_encode($this->raw)), 0, 12);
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
