<?php

namespace App\Models;

use App\Enums\WhatsappAccountStatus;
use App\Models\Concerns\BelongsToTenant;
use Database\Factories\WhatsappAccountFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * whatsapp_accounts 🏢 — Meta WhatsApp Business Account (WABA)।
 *
 * 🔒 access_token: DB में encrypted सेव होता है, और Hidden है — JSON/API response में कभी नहीं आता।
 */
#[Fillable([
    'tenant_id', 'waba_id', 'meta_business_id', 'name', 'currency', 'access_token',
    'token_expires_at', 'status', 'webhook_subscribed_at', 'connected_by',
])]
#[Hidden(['access_token'])]
class WhatsappAccount extends Model
{
    /** @use HasFactory<WhatsappAccountFactory> */
    use BelongsToTenant, HasFactory, SoftDeletes;

    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'token_expires_at' => 'datetime',
            'status' => WhatsappAccountStatus::class,
            'webhook_subscribed_at' => 'datetime',
        ];
    }

    /** @return HasMany<WhatsappNumber, $this> */
    public function numbers(): HasMany
    {
        return $this->hasMany(WhatsappNumber::class);
    }

    /** @return BelongsTo<User, $this> */
    public function connectedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'connected_by');
    }
}
