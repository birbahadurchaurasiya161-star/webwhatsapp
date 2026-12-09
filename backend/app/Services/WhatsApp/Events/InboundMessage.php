<?php

namespace App\Services\WhatsApp\Events;

use Carbon\CarbonImmutable;

/** Customer का message (text, media, location, interactive reply, reaction…) */
final readonly class InboundMessage implements WebhookEvent
{
    /**
     * @param  array{id: string, mime_type?: string, sha256?: string, caption?: string, filename?: string}|null  $media
     * @param  array<string, mixed>  $raw  provider का message object (payload column)
     */
    public function __construct(
        public string $phoneNumberIdValue,
        public ?string $wabaIdValue,
        public string $providerMessageId,
        public ?string $fromWaId,          // phone-based id; username वाले users में null हो सकता है
        public ?string $fromBsuid,         // business-scoped user id (WhatsApp usernames)
        public ?string $profileName,
        public string $messageType,        // OutboundMessage::TYPES या 'unsupported' / 'button' / 'order' …
        public ?string $text,
        public ?array $media,
        public ?string $contextMessageId,  // किस message का reply
        public CarbonImmutable $timestamp,
        public array $raw,
    ) {}

    public function type(): string
    {
        return 'message';
    }

    public function dedupeKey(): string
    {
        return 'msg:'.$this->providerMessageId;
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
