<?php

namespace App\Support\Tenancy;

use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Rules\Unique;

/**
 * Tenant-aware validation — frontend से आई हर ID current tenant के अंदर ही होनी चाहिए।
 *
 *   'contact_id' => ['required', TenantRule::exists('contacts', 'ulid')]
 *
 * Business A का user Business B के contact का ULID भेजे → "The selected contact is invalid." (422)
 * Plain Rule::exists() सिर्फ़ यह जाँचता कि ID database में कहीं है — किसके tenant में, यह नहीं।
 */
final class TenantRule
{
    public static function exists(string $table, string $column = 'id', bool $softDeletes = true): Exists
    {
        $rule = Rule::exists($table, $column)->where('tenant_id', self::tenantId());

        return $softDeletes ? $rule->whereNull('deleted_at') : $rule;
    }

    /** Current tenant में unique (दूसरे tenant में वही value हो सकती है — जैसे एक ही phone) */
    public static function unique(string $table, string $column): Unique
    {
        return Rule::unique($table, $column)->where('tenant_id', self::tenantId());
    }

    private static function tenantId(): int
    {
        // Tenant के बिना tenant validation चलना = bug; -1 से कोई row match नहीं होगी
        return app(CurrentTenant::class)->id() ?? -1;
    }
}
