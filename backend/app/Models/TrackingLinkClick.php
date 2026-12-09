<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * tracking_link_clicks 🏢 — सिर्फ़ गिनती + random click id (कोई IP / cookie / पहचान नहीं)।
 */
#[Fillable(['tenant_id', 'tracking_link_id', 'click_id', 'referrer_host', 'is_mobile', 'lead_id', 'clicked_at'])]
class TrackingLinkClick extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'is_mobile' => 'boolean',
            'clicked_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<TrackingLink, $this> */
    public function link(): BelongsTo
    {
        return $this->belongsTo(TrackingLink::class, 'tracking_link_id');
    }
}
