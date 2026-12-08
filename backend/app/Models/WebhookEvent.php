<?php

namespace App\Models;

use App\Enums\WebhookEventStatus;
use App\Enums\WebhookSource;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * webhook_events 🔀 — Meta / payment gateway से आए raw webhooks।
 *
 * BelongsToTenant scope जान-बूझकर नहीं: webhook आते समय tenant पता नहीं होता
 * (tenant_id NULL), और इन्हें system jobs process करते हैं — tenant UI नहीं।
 */
#[Fillable([
    'tenant_id', 'source', 'event_type', 'external_id', 'whatsapp_number_id', 'payload',
    'signature_valid', 'status', 'attempts', 'error', 'received_at', 'processed_at',
])]
class WebhookEvent extends Model
{
    /** इस table में created_at/updated_at नहीं — received_at / processed_at हैं */
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'source' => WebhookSource::class,
            'payload' => 'array',
            'signature_valid' => 'boolean',
            'status' => WebhookEventStatus::class,
            'received_at' => 'datetime',
            'processed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Tenant, $this> */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /** @return BelongsTo<WhatsappNumber, $this> */
    public function whatsappNumber(): BelongsTo
    {
        return $this->belongsTo(WhatsappNumber::class);
    }
}
