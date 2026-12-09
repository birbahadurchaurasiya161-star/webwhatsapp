<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Rule-based WhatsApp automation: trigger + conditions + actions (App\Services\Automation)।
 */
#[Fillable([
    'tenant_id', 'name', 'description', 'trigger', 'conditions', 'actions', 'graph', 'definition_version',
    'is_active', 'activated_at', 'priority', 'stop_processing', 'cooldown_minutes', 'created_by', 'updated_by',
])]
class Automation extends Model
{
    use BelongsToTenant, HasPublicUlid, SoftDeletes;

    public const TRIGGERS = ['keyword', 'welcome', 'outside_hours', 'unanswered', 'no_customer_reply', 'lead_created'];

    /** Inbound WhatsApp message पर चलने वाले */
    public const INBOUND_TRIGGERS = ['welcome', 'keyword', 'outside_hours'];

    /** Scheduler (हर 5 मिनट) से */
    public const FOLLOW_UP_TRIGGERS = ['unanswered', 'no_customer_reply'];

    protected function casts(): array
    {
        return [
            'conditions' => 'array',
            'actions' => 'array',
            'graph' => 'array',
            'state' => 'array',
            'is_active' => 'boolean',
            'stop_processing' => 'boolean',
            'activated_at' => 'datetime',
            'last_run_at' => 'datetime',
        ];
    }

    public function runs(): HasMany
    {
        return $this->hasMany(AutomationRun::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
