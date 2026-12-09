<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * facebook_lead_forms 🏢 — Page का Instant Form; is_enabled = इसकी leads CRM में आएँ।
 */
#[Fillable([
    'tenant_id', 'facebook_page_id', 'form_id', 'name', 'fb_status', 'is_enabled', 'assigned_user_id',
    'leads_count', 'duplicates_count', 'last_lead_at', 'last_synced_at',
])]
class FacebookLeadForm extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return [
            'is_enabled' => 'boolean',
            'last_lead_at' => 'datetime',
            'last_synced_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<FacebookPage, $this> */
    public function page(): BelongsTo
    {
        return $this->belongsTo(FacebookPage::class, 'facebook_page_id');
    }

    /** @return BelongsTo<User, $this> */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }
}
