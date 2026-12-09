<?php

namespace App\Jobs;

use App\Models\Lead;
use App\Models\Message;
use App\Models\Tenant;
use App\Services\Automation\AutomationEngine;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Automations queue में (webhook / lead बनाना तेज़ रहे)। Retry सुरक्षित — engine का dedupe key
 * (automation_runs unique) एक event पर action दोबारा नहीं चलने देता।
 */
class RunAutomations implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 120];

    /** @param  'message'|'lead'  $kind */
    public function __construct(
        public int $tenantId,
        public string $kind,
        public int $id,
    ) {}

    public function handle(AutomationEngine $engine, CurrentTenant $current): void
    {
        $tenant = Tenant::query()->find($this->tenantId);
        if (! $tenant) {
            return;
        }

        $current->runAs($tenant, function () use ($engine) {
            if ($this->kind === 'message' && ($message = Message::query()->find($this->id))) {
                $engine->handleInbound($message);
            } elseif ($this->kind === 'lead' && ($lead = Lead::query()->find($this->id))) {
                $engine->handleLeadCreated($lead);
            }
        });
    }
}
