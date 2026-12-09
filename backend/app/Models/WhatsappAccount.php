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
    'tenant_id', 'provider', 'connection_method', 'waba_id', 'meta_business_id', 'name', 'currency', 'timezone_id',
    'message_template_namespace', 'access_token', 'token_type', 'token_expires_at', 'granted_scopes',
    'status', 'account_review_status', 'business_verification_status', 'webhook_subscribed_at',
    'last_synced_at', 'last_health_check_at', 'last_error', 'reconnect_notified_at', 'connected_by',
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
            'granted_scopes' => 'array',
            'last_synced_at' => 'datetime',
            'last_health_check_at' => 'datetime',
            'reconnect_notified_at' => 'datetime',
        ];
    }

    /** @return HasMany<WhatsappNumber, $this> */
    public function numbers(): HasMany
    {
        return $this->hasMany(WhatsappNumber::class);
    }

    /** @return BelongsTo<User, $this> */
    public function templates(): HasMany
    {
        return $this->hasMany(WhatsappTemplate::class);
    }

    public function connectedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'connected_by');
    }
}
