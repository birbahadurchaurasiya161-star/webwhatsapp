<?php

namespace App\Services\WhatsApp\Data;

final readonly class SendResult
{
    public function __construct(
        public string $providerMessageId,
        public ?string $recipientWaId = null,
        public ?string $status = null,        // कुछ providers "accepted" / "held_for_quality_assessment" देते हैं
    ) {}
}
