<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Automation का एक चलना (log) — unique(automation_id, dedupe_key) duplicate trigger रोकता है */
#[Fillable([
    'tenant_id', 'automation_id', 'trigger', 'dedupe_key', 'conversation_id', 'contact_id', 'lead_id', 'message_id',
    'status', 'reason', 'results', 'created_at',
])]
class AutomationRun extends Model
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['results' => 'array'];
    }

    public function automation(): BelongsTo
    {
        return $this->belongsTo(Automation::class)->withTrashed();
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class)->withTrashed();
    }
}
