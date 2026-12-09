<?php

namespace App\Models;

use App\Enums\CampaignRecipientStatus;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * campaign_recipients 🏢 — campaign में हर contact का delivery status।
 */
#[Fillable([
    'tenant_id', 'campaign_id', 'contact_id', 'message_id', 'status', 'skip_reason', 'error_code', 'error_message',
    'sent_at', 'delivered_at', 'read_at', 'replied_at', 'failed_at',
])]
class CampaignRecipient extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return [
            'status' => CampaignRecipientStatus::class,
            'sent_at' => 'datetime',
            'delivered_at' => 'datetime',
            'read_at' => 'datetime',
            'replied_at' => 'datetime',
            'failed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Campaign, $this> */
    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }

    /** @return BelongsTo<Contact, $this> */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class)->withTrashed();
    }

    /** @return BelongsTo<Message, $this> */
    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class);
    }
}
