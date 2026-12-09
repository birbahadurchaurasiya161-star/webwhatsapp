<?php

namespace App\Console\Commands;

use App\Models\InstagramAccount;
use App\Services\Instagram\InstagramConnectionService;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Console\Command;
use Throwable;

/**
 * रोज़: हर workspace के Instagram accounts — 60-दिन वाला token ख़त्म होने से पहले refresh,
 * account अब भी Professional है या नहीं, token रद्द तो "Reconnect" + एक email।
 */
class CheckInstagramAccounts extends Command
{
    protected $signature = 'instagram:check-accounts';

    protected $description = 'Refresh Instagram tokens before they expire and flag accounts that need reconnecting';

    public function handle(InstagramConnectionService $instagram, CurrentTenant $current): int
    {
        $accounts = InstagramAccount::withoutTenantScope()
            ->with('tenant')
            ->where('status', '!=', InstagramAccount::STATUS_DISCONNECTED)
            ->whereNotNull('access_token')
            ->get();

        $counts = ['ok' => 0, 'refreshed' => 0, 'error' => 0];
        foreach ($accounts as $account) {
            try {
                $counts[$current->runAs($account->tenant, fn () => $instagram->checkHealth($account))]++;
            } catch (Throwable $e) {
                $this->warn("Workspace #{$account->tenant_id}: {$e->getMessage()}");
            }
        }

        $this->info("Checked {$accounts->count()} Instagram account(s): {$counts['refreshed']} refreshed, {$counts['error']} need reconnecting.");

        return self::SUCCESS;
    }
}
