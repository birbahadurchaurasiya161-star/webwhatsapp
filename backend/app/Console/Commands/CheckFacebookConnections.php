<?php

namespace App\Console\Commands;

use App\Enums\IntegrationStatus;
use App\Models\Integration;
use App\Services\Meta\FacebookConnectionService;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Console\Command;
use Throwable;

/**
 * रोज़: हर workspace के Facebook page tokens Meta के debug_token से जाँचो।
 * रद्द token → page "Reconnect required" + connect करने वाले admin को एक email।
 */
class CheckFacebookConnections extends Command
{
    protected $signature = 'facebook:check-connections';

    protected $description = 'Check Facebook Lead Ads tokens for every workspace and flag ones that need reconnecting';

    public function handle(FacebookConnectionService $facebook, CurrentTenant $current): int
    {
        $integrations = Integration::withoutTenantScope()
            ->with('tenant')
            ->where('provider', Integration::FACEBOOK_LEAD_ADS)
            ->where('status', '!=', IntegrationStatus::Disconnected->value)
            ->get();

        $broken = 0;
        foreach ($integrations as $integration) {
            try {
                $result = $current->runAs($integration->tenant, fn () => $facebook->checkHealth($integration));
                $broken += $result['broken'];
            } catch (Throwable $e) {
                $this->warn("Workspace #{$integration->tenant_id}: {$e->getMessage()}");
            }
        }

        $this->info("Checked {$integrations->count()} Facebook connection(s); {$broken} page(s) need reconnecting.");

        return self::SUCCESS;
    }
}
