<?php

namespace App\Models;

use App\Enums\AssignmentStrategy;
use App\Models\Concerns\BelongsToTenant;
use Database\Factories\TeamFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * teams 🏢 — Sales, Support … (agents ⟷ teams many-to-many)
 */
#[Fillable(['tenant_id', 'name', 'description', 'assignment_strategy', 'is_active'])]
class Team extends Model
{
    /** @use HasFactory<TeamFactory> */
    use BelongsToTenant, HasFactory, SoftDeletes;

    protected function casts(): array
    {
        return [
            'assignment_strategy' => AssignmentStrategy::class,
            'is_active' => 'boolean',
        ];
    }

    /** @return BelongsToMany<Agent, $this> */
    public function agents(): BelongsToMany
    {
        return $this->belongsToMany(Agent::class, 'agent_team')->withPivot('created_at');
    }

    /** @return HasMany<Conversation, $this> */
    public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class);
    }

    /** @return HasMany<Lead, $this> */
    public function leads(): HasMany
    {
        return $this->hasMany(Lead::class);
    }
}
