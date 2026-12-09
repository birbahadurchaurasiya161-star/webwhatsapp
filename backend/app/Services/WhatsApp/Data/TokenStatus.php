<?php

namespace App\Services\WhatsApp\Data;

use Carbon\CarbonImmutable;

/** Stored token की हालत (health check) */
final readonly class TokenStatus
{
    /**
     * @param  list<string>  $scopes
     * @param  list<string>  $missingScopes
     */
    public function __construct(
        public bool $valid,
        public ?string $type,                 // system_user | user | business_integration
        public ?CarbonImmutable $expiresAt,   // null = कभी expire नहीं (system user token)
        public array $scopes = [],
        public array $missingScopes = [],
        public ?string $reason = null,
    ) {}

    public function expiresWithin(int $days): bool
    {
        return $this->expiresAt !== null && $this->expiresAt->lt(CarbonImmutable::now()->addDays($days));
    }
}
