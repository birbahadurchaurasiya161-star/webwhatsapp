<?php

namespace App\Models;

use App\Enums\QualityRating;
use App\Enums\WhatsappNumberStatus;
use App\Models\Concerns\BelongsToTenant;
use Database\Factories\WhatsappNumberFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * whatsapp_numbers 🏢 — WABA के अंदर phone number।
 * ⭐ phone_number_id पूरे platform में unique — webhook आने पर इसी से tenant पहचानते हैं।
 */
#[Fillable([
    'tenant_id', 'whatsapp_account_id', 'phone_number_id', 'display_phone_number', 'verified_name',
    'quality_rating', 'messaging_limit_tier', 'status', 'is_default',
])]
class WhatsappNumber extends Model
{
    /** @use HasFactory<WhatsappNumberFactory> */
    use BelongsToTenant, HasFactory, SoftDeletes;

    protected function casts(): array
    {
        return [
            'quality_rating' => QualityRating::class,
            'status' => WhatsappNumberStatus::class,
            'is_default' => 'boolean',
        ];
    }

    /** @return BelongsTo<WhatsappAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(WhatsappAccount::class, 'whatsapp_account_id');
    }

    /** @return HasMany<Conversation, $this> */
    public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class);
    }

    /** @return HasMany<Message, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    /** @return HasMany<Campaign, $this> */
    public function campaigns(): HasMany
    {
        return $this->hasMany(Campaign::class);
    }

    /**
     * Webhook के phone_number_id से number (और उसका tenant) ढूँढना।
     * Webhook पर अभी कोई current tenant नहीं होता, इसलिए scope के बिना खोजते हैं।
     */
    public static function findByPhoneNumberId(string $phoneNumberId): ?self
    {
        return static::withoutTenantScope()->where('phone_number_id', $phoneNumberId)->first();
    }
}
