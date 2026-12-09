<?php

namespace App\Models;

use App\Enums\MessageDirection;
use App\Enums\MessageStatus;
use App\Enums\MessageType;
use App\Enums\PricingCategory;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasPublicUlid;
use Database\Factories\MessageFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * messages 🏢 — हर WhatsApp message (inbound/outbound)। सबसे बड़ी table।
 * ⭐ wa_message_id unique — Meta एक webhook दो बार भेजे तो message दो बार सेव न हो।
 */
#[Fillable([
    'tenant_id', 'conversation_id', 'contact_id', 'whatsapp_number_id', 'campaign_id', 'template_id',
    'direction', 'type', 'body', 'payload', 'media_path', 'media_mime_type', 'media_id', 'media_size', 'wa_message_id',
    'reply_to_message_id', 'status', 'error_code', 'error_message', 'sent_by_user_id',
    'pricing_category', 'billable', 'cost', 'sent_at', 'delivered_at', 'read_at', 'failed_at',
])]
class Message extends Model
{
    /** @use HasFactory<MessageFactory> */
    use BelongsToTenant, HasFactory, HasPublicUlid;

    protected function casts(): array
    {
        return [
            'direction' => MessageDirection::class,
            'type' => MessageType::class,
            'payload' => 'array',
            'status' => MessageStatus::class,
            'pricing_category' => PricingCategory::class,
            'cost' => 'decimal:4',
            'billable' => 'boolean',
            'sent_at' => 'datetime',
            'delivered_at' => 'datetime',
            'read_at' => 'datetime',
            'failed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Conversation, $this> */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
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

    /** @return BelongsTo<Campaign, $this> */
    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }

    /** Quoted reply: किस message का जवाब है */
    /** @return BelongsTo<Message, $this> */
    public function template(): BelongsTo
    {
        return $this->belongsTo(WhatsappTemplate::class, 'template_id');
    }

    public function statusEvents(): HasMany
    {
        return $this->hasMany(MessageStatusEvent::class);
    }

    public function replyTo(): BelongsTo
    {
        return $this->belongsTo(Message::class, 'reply_to_message_id');
    }

    /** किस agent ने भेजा (NULL = bot / campaign / inbound) */
    /** @return BelongsTo<User, $this> */
    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by_user_id');
    }
}
