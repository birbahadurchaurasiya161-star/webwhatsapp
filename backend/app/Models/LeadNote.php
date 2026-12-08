<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** lead_notes 🏢 — lead पर team का note (लिखने वाला ही edit/delete कर सकता है) */
#[Fillable(['tenant_id', 'lead_id', 'user_id', 'body'])]
class LeadNote extends Model
{
    use BelongsToTenant;

    /** @return BelongsTo<Lead, $this> */
    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
