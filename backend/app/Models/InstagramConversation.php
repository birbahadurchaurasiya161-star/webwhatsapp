<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasPublicUlid;
use App\Support\Tenancy\TenantPermissions;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * instagram_conversations 🏢 — एक customer (IGSID) से एक Instagram account की बातचीत।
 * Lead / Contact से link (जितना data उपलब्ध)।
 */
#[Fillable([
    'tenant_id', 'instagram_account_id', 'igsid', 'username', 'name', 'lead_id', 'contact_id', 'assigned_user_id',
    'status', 'referral', 'last_message_at', 'last_message_preview', 'last_inbound_at', 'unread_count', 'profile_fetched_at',
])]
class InstagramConversation extends Model
{
    use BelongsToTenant, HasPublicUlid;

    /** Meta: customer के आख़िरी message के बाद 24 घंटे तक ही reply */
    public const REPLY_WINDOW_HOURS = 24;

    protected function casts(): array
    {
        return [
            'referral' => 'array',
            'last_message_at' => 'datetime',
            'last_inbound_at' => 'datetime',
            'profile_fetched_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<InstagramAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(InstagramAccount::class, 'instagram_account_id');
    }

    /** @return HasMany<InstagramMessage, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(InstagramMessage::class);
    }

    /** @return BelongsTo<Lead, $this> */
    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    /** @return BelongsTo<Contact, $this> */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    /** @return BelongsTo<User, $this> */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }

    public function windowExpiresAt(): ?CarbonInterface
    {
        return $this->last_inbound_at?->copy()->addHours(self::REPLY_WINDOW_HOURS);
    }

    public function canReply(): bool
    {
        return (bool) $this->windowExpiresAt()?->isFuture();
    }

    public function displayName(): string
    {
        return $this->name ?: ($this->username ? '@'.$this->username : 'Instagram user');
    }

    /** inbox.view_all → सब; नहीं तो सिर्फ़ मुझे assigned */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return app(TenantPermissions::class)->has($user, 'inbox.view_all')
            ? $query
            : $query->where('assigned_user_id', $user->getKey());
    }
}
