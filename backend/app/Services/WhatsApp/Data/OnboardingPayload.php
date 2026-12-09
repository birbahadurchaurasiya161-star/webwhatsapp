<?php

namespace App\Services\WhatsApp\Data;

/** Embedded Signup से आया data — ids पर अंधा भरोसा नहीं, provider token से जाँचता है */
final readonly class OnboardingPayload
{
    /** @param  list<string>  $phoneNumberIds */
    public function __construct(
        public string $code,
        public ?string $wabaId = null,
        public array $phoneNumberIds = [],
        public ?string $redirectUri = null,
    ) {}
}
