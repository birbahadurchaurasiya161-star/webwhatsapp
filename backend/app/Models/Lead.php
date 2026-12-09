<?php

namespace App\Models;

use App\Enums\LeadStatus;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasPublicUlid;
use App\Support\Tenancy\TenantPermissions;
use Database\Factories\LeadFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * leads 🏢 — Sales opportunity। अपनी जानकारी (name, phone…) के साथ; contact Convert पर जुड़ता है।
 */
#[Fillable([
    'tenant_id', 'contact_id', 'lead_source_id', 'utm_source', 'utm_medium', 'utm_campaign', 'name', 'phone', 'email', 'company', 'requirement',
    'status', 'value', 'currency', 'assigned_user_id', 'team_id', 'created_by', 'expected_close_date',
    'follow_up_at', 'reminder_at', 'reminder_sent_at', 'converted_at', 'lost_at', 'lost_reason',
    'custom_attributes', 'external_source', 'external_id',
])]
class Lead extends Model
{
    /** @use HasFactory<LeadFactory> */
    use BelongsToTenant, HasFactory, HasPublicUlid, SoftDeletes;

    /**
     * Status बदलते ही converted_at / lost_at अपने-आप — dashboard का "Converted leads" इसी से गिनता है।
     * Follow-up / reminder का समय बदला → reminder दोबारा भेजा जा सकता है।
     */
    protected static function booted(): void
    {
        static::saving(function (Lead $lead): void {
            if ($lead->isDirty('status')) {
                $lead->converted_at = $lead->status === LeadStatus::Converted ? ($lead->converted_at ?? now()) : null;
                $lead->lost_at = $lead->status === LeadStatus::Lost ? ($lead->lost_at ?? now()) : null;
                if ($lead->status !== LeadStatus::Lost) {
                    $lead->lost_reason = null;
                }
            }

            if ($lead->exists && $lead->isDirty('reminder_at')) {
                $lead->reminder_sent_at = null;
            }
        });
    }

    protected function casts(): array
    {
        return [
            'status' => LeadStatus::class,
            'value' => 'decimal:2',
            'expected_close_date' => 'date',
            'follow_up_at' => 'datetime',
            'reminder_at' => 'datetime',
            'reminder_sent_at' => 'datetime',
            'converted_at' => 'datetime',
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

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<Team, $this> */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /** @return HasMany<LeadNote, $this> */
    public function notes(): HasMany
    {
        return $this->hasMany(LeadNote::class)->latest('id');
    }

    /** @return HasMany<Task, $this> */
    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }

    /** @return HasMany<LeadActivity, $this> */
    public function activities(): HasMany
    {
        return $this->hasMany(LeadActivity::class)->latest('id');
    }

    /** Reminder किसे जाए: assigned member, वरना बनाने वाला */
    public function reminderRecipient(): ?User
    {
        return $this->assignedUser ?? $this->creator;
    }

    /**
     * Data visibility — `leads.view_all` नहीं तो user सिर्फ़ वही records देखे जो उसे assign हुए या उसने बनाए।
     * (List, export, dashboard और policies — सब यही नियम इस्तेमाल करते हैं।)
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if (! self::seesAll($user)) {
            $query->where(fn (Builder $w) => $w->where('assigned_user_id', $user->getKey())->orWhere('created_by', $user->getKey()));
        }
    }

    public function isVisibleTo(User $user): bool
    {
        return self::seesAll($user) || in_array((int) $user->getKey(), [(int) $this->assigned_user_id, (int) $this->created_by], true);
    }

    public static function seesAll(User $user): bool
    {
        return app(TenantPermissions::class)->has($user, 'leads.view_all');
    }
}
