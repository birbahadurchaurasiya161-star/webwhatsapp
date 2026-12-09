<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * designs 🏢 — Image editor का editable design (JSON document) — सिर्फ़ उसी workspace का।
 */
#[Fillable(['tenant_id', 'name', 'width', 'height', 'document', 'library_asset_id', 'thumbnail_path', 'version', 'created_by', 'updated_by'])]
class Design extends Model
{
    use BelongsToTenant, HasPublicUlid;

    protected $attributes = ['version' => 1];

    protected function casts(): array
    {
        return ['document' => 'array', 'version' => 'integer'];
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(LibraryAsset::class, 'library_asset_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /** Document में इस्तेमाल हुए workspace images (ulids) */
    public function assetIds(): array
    {
        return self::referencedAssets($this->document ?? []);
    }

    public static function referencedAssets(array $document): array
    {
        $ids = collect($document['elements'] ?? [])->where('type', 'image')->pluck('asset');
        if ($bg = $document['background']['image'] ?? null) {
            $ids->push($bg);
        }

        return $ids->filter()->unique()->values()->all();
    }
}
