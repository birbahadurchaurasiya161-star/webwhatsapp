<?php

namespace App\Models;

use App\Enums\CampaignStatus;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * campaigns 🏢 — Broadcast (approved template message कई contacts को)।
 */
#[Fillable([
    'tenant_id', 'whatsapp_number_id', 'template_id', 'name', 'template_name', 'template_language', 'template_category',
    'template_variables', 'audience_filter', 'status', 'pause_reason', 'scheduled_at', 'rate_per_minute', 'started_at', 'paused_at',
    'completed_at', 'canceled_at', 'total_recipients', 'sent_count', 'delivered_count', 'read_count', 'replied_count', 'failed_count',
    'skipped_count', 'estimated_cost', 'created_by', 'updated_by',
])]
class Campaign extends Model
{
    use BelongsToTenant, HasPublicUlid, SoftDeletes;

    protected function casts(): array
    {
        return [
            'template_variables' => 'array',
            'audience_filter' => 'array',
            'status' => CampaignStatus::class,
            'scheduled_at' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'paused_at' => 'datetime',
            'canceled_at' => 'datetime',
            'estimated_cost' => 'decimal:4',
        ];
    }

    /** @return BelongsTo<WhatsappNumber, $this> */
    public function whatsappNumber(): BelongsTo
    {
        return $this->belongsTo(WhatsappNumber::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return HasMany<CampaignRecipient, $this> */
    public function recipients(): HasMany
    {
        return $this->hasMany(CampaignRecipient::class);
    }

    /** @return BelongsTo<WhatsappTemplate, $this> */
    public function template(): BelongsTo
    {
        return $this->belongsTo(WhatsappTemplate::class, 'template_id');
    }

    /** @return HasMany<Message, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }
}
