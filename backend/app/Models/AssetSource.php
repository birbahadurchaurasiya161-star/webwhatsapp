<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * asset_sources 🌐 — एक free asset source और उसकी license / API terms।
 *
 * नियम: कोई source तभी चालू (available) होता है जब
 *   1. license verify हुई हो (license_verified_at),
 *   2. stock API हो तो उसकी API terms भी verify हुई हों (api_terms_verified_at),
 *   3. stock API हो तो server .env में API key हो,
 *   4. admin ने उसे enable किया हो।
 * बिना verification किसी asset को "free / commercial use" नहीं बताया जाता।
 */
#[Fillable([
    'key', 'name', 'kind', 'asset_types', 'website_url', 'license_name', 'license_url', 'license_summary',
    'commercial_use', 'attribution_required', 'restrictions', 'api_rules', 'storage_mode',
    'license_verified_at', 'api_terms_verified_at', 'verified_by', 'verification_notes', 'is_enabled',
])]
class AssetSource extends Model
{
    public const KIND_STOCK_API = 'stock_api';

    public const KIND_BUNDLED = 'bundled';

    public const KIND_PLATFORM = 'platform';

    public const STOCK_KEYS = ['pexels', 'unsplash', 'pixabay'];

    protected function casts(): array
    {
        return [
            'asset_types' => 'array',
            'restrictions' => 'array',
            'api_rules' => 'array',
            'commercial_use' => 'boolean',
            'attribution_required' => 'boolean',
            'is_enabled' => 'boolean',
            'license_verified_at' => 'datetime',
            'api_terms_verified_at' => 'datetime',
        ];
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function isStockApi(): bool
    {
        return $this->kind === self::KIND_STOCK_API;
    }

    /** Stock API की key server पर है? (value कभी बाहर नहीं जाती) */
    public function isConfigured(): bool
    {
        return ! $this->isStockApi() || filled(config("assets.providers.{$this->key}.key"));
    }

    public function isVerified(): bool
    {
        return $this->license_verified_at !== null
            && (! $this->isStockApi() || $this->api_terms_verified_at !== null);
    }

    /** Enable करने से पहले क्या कमी है — खाली array = enable हो सकता है */
    public function enableBlockers(): array
    {
        $missing = [];
        if ($this->license_verified_at === null) {
            $missing[] = 'License not verified';
        }
        if ($this->isStockApi() && $this->api_terms_verified_at === null) {
            $missing[] = 'API terms not verified';
        }
        if (! $this->isConfigured()) {
            $missing[] = 'API key not set on the server';
        }

        return $missing;
    }

    public function isAvailable(): bool
    {
        return $this->is_enabled && $this->enableBlockers() === [];
    }

    public static function byKey(string $key): ?self
    {
        return self::query()->where('key', $key)->first();
    }
}
