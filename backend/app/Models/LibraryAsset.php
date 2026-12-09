<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * library_assets 🌐 — platform की shared library (fonts, templates, admin-uploaded images)।
 * Tenants सिर्फ़ approved assets देखते हैं, और सिर्फ़ तब जब उनका source भी चालू हो।
 */
#[Fillable([
    'asset_source_id', 'type', 'title', 'description', 'tags', 'source_url', 'source_asset_id', 'author_name', 'author_url',
    'license_name', 'license_url', 'attribution_text', 'commercial_use', 'file_path', 'mime_type', 'file_size', 'width', 'height',
    'content', 'status', 'status_reason', 'reviewed_by', 'reviewed_at', 'created_by',
])]
class LibraryAsset extends Model
{
    use HasPublicUlid;

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_DISABLED = 'disabled';

    public const TEMPLATE_TYPES = ['banner_template', 'social_template', 'whatsapp_template'];

    public const TYPES = ['image', 'illustration', 'font', ...self::TEMPLATE_TYPES];

    protected $attributes = ['status' => self::STATUS_PENDING, 'commercial_use' => true];

    protected function casts(): array
    {
        return [
            'tags' => 'array',
            'content' => 'array',
            'commercial_use' => 'boolean',
            'reviewed_at' => 'datetime',
        ];
    }

    public function source(): BelongsTo
    {
        return $this->belongsTo(AssetSource::class, 'asset_source_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /** Tenants को दिखने लायक: approved + source enabled + verified */
    public function scopeVisibleToTenants(Builder $query): Builder
    {
        $sources = AssetSource::query()->get()->filter->isAvailable()->modelKeys();

        return $query->where('status', self::STATUS_APPROVED)->whereIn('asset_source_id', $sources);
    }

    public function isTemplate(): bool
    {
        return in_array($this->type, self::TEMPLATE_TYPES, true);
    }
}
