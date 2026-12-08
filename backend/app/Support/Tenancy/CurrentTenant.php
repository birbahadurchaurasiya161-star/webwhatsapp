<?php

namespace App\Support\Tenancy;

use App\Models\Tenant;

/**
 * Tenant Context — इस request (या job) का "अभी वाला" tenant।
 *
 * - API request में: SetCurrentTenant middleware (user की membership जाँचकर) सेट करता है
 * - WhatsApp webhook में: phone_number_id से पहचाना गया tenant (runAs)
 * - Queue job में: job के साथ आया tenant_id (runAs)
 *
 * BelongsToTenant trait / TenantScope इसी से जानते हैं कि queries किस tenant तक सीमित करनी हैं।
 *
 * "Strict" mode (हर API request में चालू): अगर tenant सेट नहीं है तो tenant models की
 * queries कुछ भी नहीं लौटातीं (fail closed) — ताकि गलती से 'tenant' middleware छूट जाए
 * तब भी सारे tenants का data कभी न दिखे।
 */
class CurrentTenant
{
    private ?Tenant $tenant = null;

    private bool $strict = false;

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

    /** Tenant न हो तो tenant data बिल्कुल न दिखे (HTTP requests के लिए) */
    public function enableStrictMode(): void
    {
        $this->strict = true;
    }

    public function isStrict(): bool
    {
        return $this->strict;
    }

    /**
     * Platform mode — सिर्फ़ EnsureSuperAdmin middleware (super admin जाँचने के बाद) इस्तेमाल करे।
     * कोई tenant नहीं + strict बंद = सारे tenants का data (platform-wide reports)।
     */
    public function enterPlatformMode(): void
    {
        $this->tenant = null;
        $this->strict = false;
    }

    /** Request ख़त्म — सब साफ़ (ताकि अगली request/job में पुराना tenant न रह जाए) */
    public function forget(): void
    {
        $this->tenant = null;
        $this->strict = false;
    }

    /**
     * किसी दूसरे tenant के context में थोड़ी देर काम करके पुराना tenant वापस सेट करना।
     * (जैसे super admin, webhook या background job)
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
