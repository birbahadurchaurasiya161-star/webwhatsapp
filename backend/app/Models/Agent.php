<?php

namespace App\Models;

use App\Enums\AgentAvailability;
use App\Models\Concerns\BelongsToTenant;
use Database\Factories\AgentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * agents 🏢 — Inbox में chats लेने वाले user की इस tenant में profile।
 * (tenant_users = access/role; agents = inbox settings)
 */
#[Fillable([
    'tenant_id', 'user_id', 'display_name', 'availability', 'max_concurrent_chats',
    'last_seen_at', 'is_active',
])]
class Agent extends Model
{
    /** @use HasFactory<AgentFactory> */
    use BelongsToTenant, HasFactory;

    protected function casts(): array
    {
        return [
            'availability' => AgentAvailability::class,
            'last_seen_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsToMany<Team, $this> */
    public function teams(): BelongsToMany
    {
        return $this->belongsToMany(Team::class, 'agent_team')->withPivot('created_at');
    }

    /** इस agent को assigned chats */
    /** @return HasMany<Conversation, $this> */
    public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class, 'assigned_agent_id');
    }
}
