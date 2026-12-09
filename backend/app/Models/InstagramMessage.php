<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** instagram_messages 🏢 — DM (in = customer, out = business) */
#[Fillable([
    'tenant_id', 'instagram_conversation_id', 'mid', 'direction', 'type', 'body', 'attachments', 'reactions',
    'is_deleted', 'sent_by_user_id', 'status', 'error', 'sent_at', 'read_at',
])]
class InstagramMessage extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return [
            'attachments' => 'array',
            'reactions' => 'array',
            'is_deleted' => 'boolean',
            'sent_at' => 'datetime',
            'read_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<InstagramConversation, $this> */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(InstagramConversation::class, 'instagram_conversation_id');
    }

    /** @return BelongsTo<User, $this> */
    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by_user_id');
    }
}
