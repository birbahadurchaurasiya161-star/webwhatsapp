<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * team_invitations 🏢 — pending / accepted invites।
 *
 * Plain token सिर्फ़ email में जाता है; DB में उसका SHA-256 hash।
 */
#[Fillable([
    'tenant_id', 'email', 'name', 'role_id', 'token_hash', 'invited_by',
    'expires_at', 'accepted_at', 'accepted_by', 'last_sent_at',
])]
class TeamInvitation extends Model
{
    use BelongsToTenant, HasPublicUlid;

    public const VALID_DAYS = 7;

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'accepted_at' => 'datetime',
            'last_sent_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Role, $this> */
    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    /** @return BelongsTo<User, $this> */
    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by');
    }

    /** @return BelongsTo<Tenant, $this> */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /** नया random token — plain value लौटाता है (सिर्फ़ email के लिए), hash model में */
    public function issueToken(): string
    {
        $token = Str::random(64);
        $this->token_hash = self::hashToken($token);
        $this->expires_at = now()->addDays(self::VALID_DAYS);

        return $token;
    }

    /** Public link से invite ढूँढना — tenant scope के बिना (user अभी login नहीं) */
    public static function findByToken(string $token): ?self
    {
        return static::withoutTenantScope()
            ->where('token_hash', self::hashToken($token))
            ->first();
    }

    public function isPending(): bool
    {
        return $this->accepted_at === null;
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }

    public function scopePending(Builder $query): void
    {
        $query->whereNull('accepted_at');
    }
}
