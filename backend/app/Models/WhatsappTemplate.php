<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * WhatsApp message template (provider की local copy)।
 * 24 घंटे की customer service window के बाहर सिर्फ़ APPROVED template भेजा जा सकता है।
 * Status / category strings provider से जैसे आएँ वैसे (Meta नए status जोड़ता रहता है) — enum नहीं।
 */
#[Fillable([
    'tenant_id', 'whatsapp_account_id', 'provider_template_id', 'name', 'language', 'category', 'status',
    'quality_score', 'components', 'rejected_reason', 'created_by', 'last_synced_at',
])]
class WhatsappTemplate extends Model
{
    use BelongsToTenant, HasPublicUlid;

    public const CATEGORIES = ['MARKETING', 'UTILITY', 'AUTHENTICATION'];

    public const STATUS_APPROVED = 'APPROVED';

    protected function casts(): array
    {
        return [
            'components' => 'array',
            'last_synced_at' => 'datetime',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(WhatsappAccount::class, 'whatsapp_account_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class, 'template_id');
    }

    public function isSendable(): bool
    {
        return $this->status === self::STATUS_APPROVED;
    }
}
