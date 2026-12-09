<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * tenant_assets 🏢 — एक workspace का अपना asset; दूसरे workspace को कभी नहीं दिखता (tenant scope)।
 *
 * origin: upload (अपनी फ़ाइल — rights confirmation ज़रूरी) | stock (Pexels / Unsplash / Pixabay से saved) | design (template से बना)
 * status: pending (review बाकी) | approved | disabled — campaigns / designs में सिर्फ़ approved इस्तेमाल होते हैं।
 */
#[Fillable([
    'tenant_id', 'origin', 'asset_source_id', 'library_asset_id', 'type', 'title', 'tags', 'source_url', 'source_asset_id',
    'author_name', 'author_url', 'license_type', 'license_name', 'license_url', 'attribution_text',
    'rights_confirmed_at', 'rights_confirmed_by', 'file_path', 'external_url', 'thumbnail_url', 'mime_type', 'file_size',
    'width', 'height', 'content', 'status', 'status_reason', 'reviewed_by', 'reviewed_at', 'created_by',
])]
class TenantAsset extends Model
{
    use BelongsToTenant, HasPublicUlid;

    public const ORIGIN_UPLOAD = 'upload';

    public const ORIGIN_STOCK = 'stock';

    public const ORIGIN_DESIGN = 'design';

    /** Upload पर license type — "unknown" जानबूझकर नहीं: बिना rights के upload नहीं */
    public const LICENSE_TYPES = [
        'own' => 'Created by us (we own the copyright)',
        'licensed' => 'Licensed / purchased with permission',
        'public_domain' => 'Public domain / CC0 (verified)',
        'stock' => 'Free stock license',
        'platform_template' => 'Platform template',
    ];

    protected $attributes = ['status' => LibraryAsset::STATUS_PENDING];

    protected function casts(): array
    {
        return [
            'tags' => 'array',
            'content' => 'array',
            'rights_confirmed_at' => 'datetime',
            'reviewed_at' => 'datetime',
        ];
    }

    public function source(): BelongsTo
    {
        return $this->belongsTo(AssetSource::class, 'asset_source_id');
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(LibraryAsset::class, 'library_asset_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
