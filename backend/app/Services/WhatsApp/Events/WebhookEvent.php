<?php

namespace App\Services\WhatsApp\Events;

/**
 * Provider webhook → normalized event। Routing (tenant पहचान) phone_number_id या waba_id से;
 * dedupeKey से webhook_events में duplicate रोके जाते हैं।
 */
interface WebhookEvent
{
    public function type(): string;

    public function dedupeKey(): string;

    public function phoneNumberId(): ?string;

    public function wabaId(): ?string;
}
