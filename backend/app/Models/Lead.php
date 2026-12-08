<?php

namespace App\Models;

use App\Enums\LeadStatus;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasPublicUlid;
use Database\Factories\LeadFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * leads 🏢 — Sales opportunity। एक contact के कई leads हो सकते हैं।
 */
#[Fillable([
    'tenant_id', 'contact_id', 'lead_source_id', 'title', 'status', 'value', 'currency',
    'assigned_user_id', 'team_id', 'expected_close_date', 'won_at', 'lost_at', 'lost_reason',
    'notes', 'custom_attributes',
])]
class Lead extends Model
{
    /** @use HasFactory<LeadFactory> */
    use BelongsToTenant, HasFactory, HasPublicUlid, SoftDeletes;

    /**
     * Status बदलते ही won_at / lost_at अपने-आप — dashboard का "Converted leads" इसी से गिनता है।
     * (पहले से दी गई तारीख, जैसे import, बनी रहती है।)
     */
    protected static function booted(): void
    {
        static::saving(function (Lead $lead): void {
            if (! $lead->isDirty('status')) {
                return;
            }

            $lead->won_at = $lead->status === LeadStatus::Won ? ($lead->won_at ?? now()) : null;
            $lead->lost_at = $lead->status === LeadStatus::Lost ? ($lead->lost_at ?? now()) : null;
        });
    }

    protected function casts(): array
    {
        return [
            'status' => LeadStatus::class,
            'value' => 'decimal:2',
            'expected_close_date' => 'date',
            'won_at' => 'datetime',
            'lost_at' => 'datetime',
            'custom_attributes' => 'array',
        ];
    }

    /** @return BelongsTo<Contact, $this> */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    /** @return BelongsTo<LeadSource, $this> */
    public function source(): BelongsTo
    {
        return $this->belongsTo(LeadSource::class, 'lead_source_id');
    }

    /** @return BelongsTo<User, $this> */
    public function assignedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }

    /** @return BelongsTo<Team, $this> */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }
}
