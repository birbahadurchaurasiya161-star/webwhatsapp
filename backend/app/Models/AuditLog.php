<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use LogicException;

/**
 * audit_logs 🔀 — किसने कब क्या बदला। Append-only: बनने के बाद कभी update/delete नहीं।
 *
 * BelongsToTenant: tenant के अंदर सिर्फ़ उसी के logs दिखते हैं; tenant_id NULL (platform-level,
 * super admin actions) tenant users को कभी नहीं दिखते।
 */
#[Fillable([
    'tenant_id', 'user_id', 'impersonator_id', 'event', 'auditable_type', 'auditable_id',
    'old_values', 'new_values', 'ip_address', 'user_agent',
])]
class AuditLog extends Model
{
    use BelongsToTenant;

    /** सिर्फ़ created_at — log बदलता नहीं */
    public const UPDATED_AT = null;

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Audit logs are append-only and cannot be updated.'));
        static::deleting(fn () => throw new LogicException('Audit logs are append-only and cannot be deleted.'));
    }

    protected function casts(): array
    {
        return [
            'old_values' => 'array',
            'new_values' => 'array',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Super admin "Login as" करके action किया हो तो वह */
    /** @return BelongsTo<User, $this> */
    public function impersonator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'impersonator_id');
    }

    /** जिस record पर action हुआ (Contact, Campaign …) */
    /** @return MorphTo<Model, $this> */
    public function auditable(): MorphTo
    {
        return $this->morphTo();
    }
}
