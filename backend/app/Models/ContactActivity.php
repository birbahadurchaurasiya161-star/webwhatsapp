<?php

namespace App\Models;

use App\Enums\ContactActivityType;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * contact_activities 🏢 — contact की timeline। Append-only (बनने के बाद बदलती नहीं)।
 */
#[Fillable(['tenant_id', 'contact_id', 'user_id', 'type', 'description', 'changes'])]
class ContactActivity extends Model
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Contact activities are append-only.'));
    }

    protected function casts(): array
    {
        return [
            'type' => ContactActivityType::class,
            'changes' => 'array',
        ];
    }

    /** @return BelongsTo<Contact, $this> */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class)->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
