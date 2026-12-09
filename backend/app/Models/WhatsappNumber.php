<?php

namespace App\Models;

use App\Enums\QualityRating;
use App\Enums\WhatsappNumberStatus;
use App\Models\Concerns\BelongsToTenant;
use Database\Factories\WhatsappNumberFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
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
    'name_status', 'code_verification_status', 'quality_rating', 'quality_updated_at', 'messaging_limit_tier',
    'throughput_level', 'platform_type', 'is_test_number', 'two_step_pin', 'registered_at', 'status', 'is_default', 'last_synced_at',
])]
#[Hidden(['two_step_pin'])]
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
            'is_test_number' => 'boolean',
            'two_step_pin' => 'encrypted',
            'registered_at' => 'datetime',
            'quality_updated_at' => 'datetime',
            'last_synced_at' => 'datetime',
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
