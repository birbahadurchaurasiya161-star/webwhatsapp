<?php

namespace App\Models;

use App\Enums\ConversationStatus;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasPublicUlid;
use Database\Factories\ConversationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * conversations 🏢 — Contact + WhatsApp number के बीच chat thread (Team Inbox की एक row)।
 */
#[Fillable([
    'tenant_id', 'contact_id', 'whatsapp_number_id', 'assigned_agent_id', 'team_id', 'status',
    'last_message_at', 'last_message_preview', 'last_inbound_at', 'window_expires_at',
    'unread_count', 'first_response_at', 'resolved_at',
])]
class Conversation extends Model
{
    /** @use HasFactory<ConversationFactory> */
    use BelongsToTenant, HasFactory, HasPublicUlid;

    protected function casts(): array
    {
        return [
            'status' => ConversationStatus::class,
            'last_message_at' => 'datetime',
            'last_inbound_at' => 'datetime',
            'window_expires_at' => 'datetime',
            'first_response_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Contact, $this> */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    /** @return BelongsTo<WhatsappNumber, $this> */
    public function whatsappNumber(): BelongsTo
    {
        return $this->belongsTo(WhatsappNumber::class);
    }

    /** @return BelongsTo<Agent, $this> */
    public function assignedAgent(): BelongsTo
    {
        return $this->belongsTo(Agent::class, 'assigned_agent_id');
    }

    /** @return BelongsTo<Team, $this> */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /** @return HasMany<ConversationNote, $this> */
    public function notes(): HasMany
    {
        return $this->hasMany(ConversationNote::class);
    }

    /** @return HasMany<Message, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    /**
     * WhatsApp 24-घंटे window खुली है? (हाँ → free-form message; नहीं → सिर्फ़ template)
     */
    public function isWithinServiceWindow(): bool
    {
        return $this->window_expires_at !== null && $this->window_expires_at->isFuture();
    }
}
