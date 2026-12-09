<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * WhatsApp provider API call log (tenant-wise) — debugging / support के लिए।
 * कभी नहीं: access token, app secret, message body, customer data। 30 दिन बाद prune।
 */
#[Fillable([
    'tenant_id', 'whatsapp_account_id', 'operation', 'method', 'endpoint', 'http_status', 'success',
    'error_kind', 'error_code', 'error_message', 'fbtrace_id', 'duration_ms', 'created_at',
])]
class WhatsappApiLog extends Model
{
    use BelongsToTenant;

    public const RETENTION_DAYS = 30;

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'success' => 'boolean',
            'created_at' => 'datetime',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(WhatsappAccount::class, 'whatsapp_account_id');
    }
}
