<?php

namespace App\Models;

use App\Enums\OptInStatus;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasPublicUlid;
use App\Support\Tenancy\TenantPermissions;
use Database\Factories\ContactFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * contacts 🏢 — ग्राहक / WhatsApp user। (tenant_id, phone) unique।
 */
#[Fillable([
    'tenant_id', 'name', 'phone', 'wa_id', 'bsuid', 'email', 'company', 'address', 'country_code', 'avatar_path',
    'opt_in_status', 'opted_in_at', 'opted_out_at', 'marketing_opted_out_at', 'source', 'customer_since', 'custom_attributes',
    'owner_user_id', 'last_message_at',
])]
class Contact extends Model
{
    /** @use HasFactory<ContactFactory> */
    use BelongsToTenant, HasFactory, HasPublicUlid, SoftDeletes;

    protected function casts(): array
    {
        return [
            'opt_in_status' => OptInStatus::class,
            'opted_in_at' => 'datetime',
            'opted_out_at' => 'datetime',
            'marketing_opted_out_at' => 'datetime',
            'custom_attributes' => 'array',
            'last_message_at' => 'datetime',
            'customer_since' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    /** @return HasMany<Lead, $this> */
    public function leads(): HasMany
    {
        return $this->hasMany(Lead::class);
    }

    /** @return HasMany<Task, $this> */
    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }

    /** @return HasMany<Conversation, $this> */
    /** @return BelongsToMany<ContactList, $this> */
    public function lists(): BelongsToMany
    {
        return $this->belongsToMany(ContactList::class, 'contact_list_members');
    }

    public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class);
    }

    /** @return HasMany<Message, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    /** Timeline (नया पहले) @return HasMany<ContactActivity, $this> */
    public function activities(): HasMany
    {
        return $this->hasMany(ContactActivity::class)->latest('id');
    }

    /** @return HasMany<CampaignRecipient, $this> */
    public function campaignRecipients(): HasMany
    {
        return $this->hasMany(CampaignRecipient::class);
    }

    /** Campaign/marketing message भेज सकते हैं? (opt-out वालों को कभी नहीं) */
    public function canReceiveMarketing(): bool
    {
        return $this->opt_in_status === OptInStatus::OptedIn;
    }

    /**
     * Data visibility — `contacts.view_all` नहीं तो user सिर्फ़ वही records देखे जिनका वह owner है।
     * (List, export, dashboard और policies — सब यही नियम इस्तेमाल करते हैं।)
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if (! self::seesAll($user)) {
            $query->where(fn (Builder $w) => $w->where('owner_user_id', $user->getKey()));
        }
    }

    public function isVisibleTo(User $user): bool
    {
        return self::seesAll($user) || (int) $this->owner_user_id === (int) $user->getKey();
    }

    public static function seesAll(User $user): bool
    {
        return app(TenantPermissions::class)->has($user, 'contacts.view_all');
    }
}
