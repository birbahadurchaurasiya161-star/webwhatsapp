<?php

namespace App\Console\Commands;

use App\Models\AutomationFlowWait;
use App\Models\Tenant;
use App\Services\Automation\FlowRunner;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Console\Command;

/**
 * php artisan automations:resume-waits — scheduler हर मिनट (routes/console.php)।
 * Flow builder के "Wait" nodes: जिनका समय हो गया, उन्हें अपने tenant context में आगे चलाना।
 */
class ResumeAutomationWaits extends Command
{
    protected $signature = 'automations:resume-waits {--limit=500}';

    protected $description = 'Continue automation flows whose wait step has finished';

    public function handle(FlowRunner $flows, CurrentTenant $current): int
    {
        $due = AutomationFlowWait::withoutTenantScope()->where('status', 'waiting')->where('resume_at', '<=', now())
            ->orderBy('resume_at')->limit(max(1, (int) $this->option('limit')))->get()->groupBy('tenant_id');

        $count = 0;
        foreach (Tenant::query()->whereIn('id', $due->keys())->get() as $tenant) {
            $current->runAs($tenant, function () use ($due, $tenant, $flows, &$count) {
                foreach ($due[$tenant->id] as $wait) {
                    try {
                        $flows->resume($wait);
                        $count++;
                    } catch (\Throwable $e) {
                        report($e);
                    }
                }
            });
        }
        $this->info("Automation waits resumed: {$count}.");

        return self::SUCCESS;
    }
}
