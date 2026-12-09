<?php

namespace App\Console\Commands;

use App\Enums\CampaignStatus;
use App\Models\Campaign;
use App\Models\Tenant;
use App\Services\Billing\Entitlements;
use App\Services\Campaigns\CampaignSender;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Console\Command;
use Throwable;

/**
 * php artisan campaigns:run — scheduler हर मिनट (routes/console.php)।
 * Scheduled time आई campaigns शुरू करो, running campaigns का अगला batch (rate_per_minute) queue करो।
 */
class RunCampaigns extends Command
{
    protected $signature = 'campaigns:run';

    protected $description = 'Start due WhatsApp campaigns and queue the next batch of messages';

    public function handle(CampaignSender $sender, CurrentTenant $current): int
    {
        $due = Campaign::withoutTenantScope()
            ->where(fn ($q) => $q->where('status', CampaignStatus::Scheduled->value)->where('scheduled_at', '<=', now()))
            ->orWhere('status', CampaignStatus::Running->value)
            ->get(['id', 'tenant_id']);

        $queued = 0;
        foreach ($due->groupBy('tenant_id') as $tenantId => $campaigns) {
            $tenant = Tenant::query()->find($tenantId);
            if (! $tenant) {
                continue;
            }
            // Plan में campaigns नहीं → scheduled campaign शुरू नहीं होगा (running वाले पूरे होते हैं — आधा भेजा नहीं छोड़ते)
            $allowed = app(Entitlements::class)->hasFeature($tenant, 'campaigns');
            $current->runAs($tenant, function () use ($campaigns, $sender, &$queued, $allowed) {
                foreach ($campaigns as $row) {
                    try {
                        $campaign = Campaign::query()->find($row->id);
                        if ($campaign?->status === CampaignStatus::Scheduled && $allowed) {
                            $sender->launch($campaign);
                            $campaign->refresh();
                        }
                        if ($campaign?->status === CampaignStatus::Running) {
                            $queued += $sender->tick($campaign);
                        }
                    } catch (Throwable $e) {
                        report($e);   // एक campaign की गड़बड़ी बाकी को न रोके
                    }
                }
            });
        }
        $this->info("Campaign messages queued: {$queued}.");

        return self::SUCCESS;
    }
}
