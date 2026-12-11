<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Flow का "Wait" node — run यहाँ रुका है, resume_at पर आगे (automations:resume-waits) */
#[Fillable([
    'tenant_id', 'automation_id', 'automation_run_id', 'node_id', 'conversation_id', 'contact_id', 'lead_id', 'message_id',
    'resume_at', 'status',
])]
class AutomationFlowWait extends Model
{
    use BelongsToTenant;

    protected function casts(): array
    {
        return ['resume_at' => 'datetime'];
    }

    public function automation(): BelongsTo
    {
        return $this->belongsTo(Automation::class);
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(AutomationRun::class, 'automation_run_id');
    }
}
