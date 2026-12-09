<?php

namespace App\Models;

use App\Enums\LeadActivityType;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** lead_activities 🏢 — lead की timeline। Append-only। */
#[Fillable(['tenant_id', 'lead_id', 'user_id', 'type', 'description', 'changes'])]
class LeadActivity extends Model
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Lead activities are append-only.'));
    }

    protected function casts(): array
    {
        return [
            'type' => LeadActivityType::class,
            'changes' => 'array',
        ];
    }

    /** @return BelongsTo<Lead, $this> */
    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class)->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
