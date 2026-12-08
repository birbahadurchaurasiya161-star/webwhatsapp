<?php

namespace App\Support\Tenancy;

use RuntimeException;

/**
 * कोई code किसी दूसरे tenant में data लिखने / tenant बदलने की कोशिश करे तो यह error।
 * यह user की गलती नहीं, code का bug है — इसलिए 500 + log (चुपचाप save नहीं)।
 */
class TenantViolation extends RuntimeException
{
    public static function crossTenantWrite(string $model, ?int $given, int $current): self
    {
        return new self("Refusing to save {$model} for tenant #{$given} while the current tenant is #{$current}.");
    }

    public static function tenantChange(string $model): self
    {
        return new self("The tenant of an existing {$model} cannot be changed.");
    }
}
