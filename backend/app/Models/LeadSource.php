<?php

namespace App\Models;

use App\Enums\LeadSourceType;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * lead_sources 🏢 — Lead कहाँ से आया।
 * नया tenant बनते ही 7 default (is_system) sources (Tenant::booted); Owner / Admin अपने custom sources
 * बना सकते हैं (lead_sources.manage)। System sources delete नहीं होते, सिर्फ़ deactivate।
 */
#[Fillable(['tenant_id', 'name', 'slug', 'type', 'is_system', 'is_active'])]
class LeadSource extends Model
{
    use BelongsToTenant;

    /** utm_source के आम छोटे नाम → source slug (lead बिना source के आए तो) */
    public const UTM_ALIASES = [
        'fb' => 'facebook',
        'facebook' => 'facebook',
        'meta' => 'facebook',
        'ig' => 'instagram',
        'instagram' => 'instagram',
        'google' => 'google-ads',
        'google-ads' => 'google-ads',
        'adwords' => 'google-ads',
        'yt' => 'youtube',
        'youtube' => 'youtube',
        'whatsapp' => 'whatsapp',
        'wa' => 'whatsapp',
        'website' => 'website',
    ];

    protected function casts(): array
    {
        return [
            'type' => LeadSourceType::class,
            'is_system' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    /** @return HasMany<Lead, $this> */
    public function leads(): HasMany
    {
        return $this->hasMany(Lead::class);
    }

    /** utm_source से इसी tenant का active source (alias या slug / name match) */
    public static function matchUtm(?string $utmSource): ?self
    {
        $key = Str::slug((string) $utmSource);
        if ($key === '') {
            return null;
        }
        $slug = self::UTM_ALIASES[$key] ?? $key;

        return self::query()->where('is_active', true)->where('slug', $slug)->first();
    }
}
