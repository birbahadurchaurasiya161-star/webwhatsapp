<?php

namespace App\Console\Commands;

use App\Models\Automation;
use App\Models\Tenant;
use App\Services\Automation\AutomationEngine;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Console\Command;

/**
 * php artisan automations:follow-ups — scheduler हर 5 मिनट (routes/console.php)।
 * "Team ने जवाब नहीं दिया" / "Customer ने जवाब नहीं दिया" rules; dedupe key से हर message पर एक ही बार।
 */
class RunAutomationFollowUps extends Command
{
    protected $signature = 'automations:follow-ups';

    protected $description = 'Run WhatsApp follow-up automations (unanswered chats, no customer reply)';

    public function handle(AutomationEngine $engine, CurrentTenant $current): int
    {
        $tenantIds = Automation::withoutTenantScope()->where('is_active', true)
            ->whereIn('trigger', Automation::FOLLOW_UP_TRIGGERS)->distinct()->pluck('tenant_id');

        $total = 0;
        foreach (Tenant::query()->whereIn('id', $tenantIds)->get() as $tenant) {
            $total += (int) $current->runAs($tenant, fn () => $engine->runFollowUps());
        }
        $this->info("Follow-up automations run: {$total}.");

        return self::SUCCESS;
    }
}
