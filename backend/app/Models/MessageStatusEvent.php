<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Message status history (sent / delivered / read / failed) — provider webhooks जैसे आए।
 * Meta कभी-कभी गलत क्रम में भेजता है; messages.status सिर्फ़ आगे बढ़ता है, यहाँ पूरी history रहती है।
 */
#[Fillable([
    'tenant_id', 'message_id', 'wa_message_id', 'status', 'recipient_id', 'error_code', 'error_title',
    'pricing', 'occurred_at', 'received_at',
])]
class MessageStatusEvent extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'pricing' => 'array',
            'occurred_at' => 'datetime',
            'received_at' => 'datetime',
        ];
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class);
    }
}
