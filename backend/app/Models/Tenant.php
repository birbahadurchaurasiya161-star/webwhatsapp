<?php

namespace App\Models;

use App\Enums\LeadSourceType;
use App\Enums\TenantStatus;
use App\Models\Concerns\HasPublicUlid;
use Database\Factories\TenantFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * tenants 🌐 — एक company / workspace।
 */
#[Fillable([
    'name', 'slug', 'email', 'phone', 'country_code', 'timezone',
    'currency', 'locale', 'status', 'trial_ends_at', 'settings',
])]
class Tenant extends Model
{
    /** @use HasFactory<TenantFactory> */
    use HasFactory, HasPublicUlid, SoftDeletes;

    /** नया tenant बनते ही ये lead sources अपने-आप बनते हैं (is_system — delete नहीं, सिर्फ़ deactivate) */
    public const DEFAULT_LEAD_SOURCES = [
        ['name' => 'Website', 'slug' => 'website', 'type' => LeadSourceType::Website],
        ['name' => 'Facebook', 'slug' => 'facebook', 'type' => LeadSourceType::FacebookAds],
        ['name' => 'Instagram', 'slug' => 'instagram', 'type' => LeadSourceType::Instagram],
        ['name' => 'WhatsApp', 'slug' => 'whatsapp', 'type' => LeadSourceType::Whatsapp],
        ['name' => 'Google Ads', 'slug' => 'google-ads', 'type' => LeadSourceType::GoogleAds],
        ['name' => 'YouTube', 'slug' => 'youtube', 'type' => LeadSourceType::Youtube],
        ['name' => 'Manual Entry', 'slug' => 'manual', 'type' => LeadSourceType::Manual],
    ];

    protected static function booted(): void
    {
        static::created(function (Tenant $tenant): void {
            foreach (self::DEFAULT_LEAD_SOURCES as $source) {
                $tenant->leadSources()->create([...$source, 'is_system' => true]);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'status' => TenantStatus::class,
            'trial_ends_at' => 'datetime',
            'settings' => 'array',
        ];
    }

    // ---------- Members & access ----------

    /** @return HasMany<TenantUser, $this> */
    public function memberships(): HasMany
    {
        return $this->hasMany(TenantUser::class);
    }

    /** @return BelongsToMany<User, $this, TenantUser> */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'tenant_users')
            ->using(TenantUser::class)
            ->withPivot(['id', 'role_id', 'status', 'invited_by', 'invited_at', 'joined_at'])
            ->withTimestamps();
    }

    /** इस tenant के custom roles (system roles इसमें नहीं — Role::availableTo() देखें) */
    /** @return HasMany<Role, $this> */
    public function roles(): HasMany
    {
        return $this->hasMany(Role::class);
    }

    /** @return HasMany<Team, $this> */
    public function teams(): HasMany
    {
        return $this->hasMany(Team::class);
    }

    /** @return HasMany<Agent, $this> */
    public function agents(): HasMany
    {
        return $this->hasMany(Agent::class);
    }

    // ---------- Billing ----------

    /** @return HasMany<Subscription, $this> */
    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    /** सबसे नई subscription = अभी का plan */
    /** @return HasOne<Subscription, $this> */
    public function latestSubscription(): HasOne
    {
        return $this->hasOne(Subscription::class)->latestOfMany();
    }

    /** Business का owner (पहली owner membership) */
    /** @return HasOne<TenantUser, $this> */
    public function ownerMembership(): HasOne
    {
        return $this->hasOne(TenantUser::class)
            ->whereRelation('role', 'slug', Role::OWNER)
            ->orderBy('id');
    }

    // ---------- CRM ----------

    /** @return HasMany<Contact, $this> */
    public function contacts(): HasMany
    {
        return $this->hasMany(Contact::class);
    }

    /** @return HasMany<LeadSource, $this> */
    public function leadSources(): HasMany
    {
        return $this->hasMany(LeadSource::class);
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

    // ---------- WhatsApp ----------

    /** @return HasMany<WhatsappAccount, $this> */
    public function whatsappAccounts(): HasMany
    {
        return $this->hasMany(WhatsappAccount::class);
    }

    /** @return HasMany<WhatsappNumber, $this> */
    public function whatsappNumbers(): HasMany
    {
        return $this->hasMany(WhatsappNumber::class);
    }

    /** @return HasMany<Conversation, $this> */
    public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class);
    }

    /** @return HasMany<Message, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    /** @return HasMany<Campaign, $this> */
    public function campaigns(): HasMany
    {
        return $this->hasMany(Campaign::class);
    }

    // ---------- System ----------

    /** @return HasMany<Integration, $this> */
    public function integrations(): HasMany
    {
        return $this->hasMany(Integration::class);
    }

    /** @return HasMany<WebhookEvent, $this> */
    public function webhookEvents(): HasMany
    {
        return $this->hasMany(WebhookEvent::class);
    }

    /** @return HasMany<AuditLog, $this> */
    public function auditLogs(): HasMany
    {
        return $this->hasMany(AuditLog::class);
    }
}
