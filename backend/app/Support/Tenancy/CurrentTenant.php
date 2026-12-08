<?php

namespace App\Support\Tenancy;

use App\Models\Tenant;

/**
 * इस request (या job) का "अभी वाला" tenant।
 *
 * - Web request में: login user का चुना हुआ workspace (middleware सेट करेगा — Auth step में)
 * - WhatsApp webhook में: phone_number_id से पहचाना गया tenant
 * - Queue job में: job के साथ आया tenant_id
 *
 * BelongsToTenant trait इसी से जानता है कि queries किस tenant तक सीमित करनी हैं।
 */
class CurrentTenant
{
    private ?Tenant $tenant = null;

    public function set(?Tenant $tenant): void
    {
        $this->tenant = $tenant;
    }

    public function get(): ?Tenant
    {
        return $this->tenant;
    }

    public function id(): ?int
    {
        return $this->tenant?->getKey();
    }

    public function check(): bool
    {
        return $this->tenant !== null;
    }

    public function forget(): void
    {
        $this->tenant = null;
    }

    /**
     * किसी दूसरे tenant के context में थोड़ी देर काम करके पुराना tenant वापस सेट करना।
     * (जैसे super admin या background job)
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function runAs(Tenant $tenant, callable $callback): mixed
    {
        $previous = $this->tenant;
        $this->tenant = $tenant;

        try {
            return $callback();
        } finally {
            $this->tenant = $previous;
        }
    }
}
