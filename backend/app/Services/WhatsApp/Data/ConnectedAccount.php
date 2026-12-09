<?php

namespace App\Services\WhatsApp\Data;

use Carbon\CarbonImmutable;

/** Onboarding का नतीजा — token (encrypt करके save होगा) + WABA + numbers */
final readonly class ConnectedAccount
{
    /**
     * @param  list<string>  $scopes
     * @param  list<NumberSnapshot>  $numbers
     */
    public function __construct(
        public string $accessToken,
        public string $tokenType,
        public ?CarbonImmutable $expiresAt,
        public array $scopes,
        public AccountSnapshot $account,
        public array $numbers,
    ) {}

    /** Debug / log में token कभी न दिखे */
    public function __debugInfo(): array
    {
        return ['tokenType' => $this->tokenType, 'account' => $this->account->wabaId, 'numbers' => count($this->numbers)];
    }
}
