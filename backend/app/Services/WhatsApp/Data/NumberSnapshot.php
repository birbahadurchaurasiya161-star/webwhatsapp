<?php

namespace App\Services\WhatsApp\Data;

/** Provider पर phone number की current हालत (quality, limit, name approval…) */
final readonly class NumberSnapshot
{
    public function __construct(
        public string $phoneNumberId,
        public string $displayPhoneNumber,
        public ?string $verifiedName = null,
        public ?string $nameStatus = null,
        public ?string $codeVerificationStatus = null,
        public string $qualityRating = 'unknown',     // green | yellow | red | unknown
        public ?string $messagingLimitTier = null,
        public ?string $throughputLevel = null,
        public ?string $platformType = null,
        public ?string $providerStatus = null,       // CONNECTED, FLAGGED, RESTRICTED, PENDING …
        public bool $isTestNumber = false,           // Meta developer test number (सिर्फ़ verified recipients)
    ) {}

    /** @return array<string, mixed> whatsapp_numbers columns */
    public function toAttributes(): array
    {
        return array_filter([
            'phone_number_id' => $this->phoneNumberId,
            'display_phone_number' => $this->displayPhoneNumber,
            'verified_name' => $this->verifiedName,
            'name_status' => $this->nameStatus,
            'code_verification_status' => $this->codeVerificationStatus,
            'quality_rating' => $this->qualityRating,
            'messaging_limit_tier' => $this->messagingLimitTier,
            'throughput_level' => $this->throughputLevel,
            'platform_type' => $this->platformType,
            'is_test_number' => $this->isTestNumber,
        ], fn ($v) => $v !== null);
    }
}
