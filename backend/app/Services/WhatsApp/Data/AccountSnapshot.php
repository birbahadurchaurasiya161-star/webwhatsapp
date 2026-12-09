<?php

namespace App\Services\WhatsApp\Data;

/** Provider पर WABA की current हालत */
final readonly class AccountSnapshot
{
    public function __construct(
        public string $wabaId,
        public ?string $name = null,
        public ?string $currency = null,
        public ?string $timezoneId = null,
        public ?string $templateNamespace = null,
        public ?string $reviewStatus = null,
        public ?string $businessVerificationStatus = null,
        public ?string $businessId = null,
    ) {}

    /** @return array<string, mixed> whatsapp_accounts columns */
    public function toAttributes(): array
    {
        return array_filter([
            'waba_id' => $this->wabaId,
            'name' => $this->name,
            'currency' => $this->currency,
            'timezone_id' => $this->timezoneId,
            'message_template_namespace' => $this->templateNamespace,
            'account_review_status' => $this->reviewStatus,
            'business_verification_status' => $this->businessVerificationStatus,
            'meta_business_id' => $this->businessId,
        ], fn ($v) => $v !== null);
    }
}
