<?php

namespace App\Console\Commands;

use App\Models\WhatsappAccount;
use App\Models\WhatsappApiLog;
use App\Services\WhatsApp\WhatsAppConnectionService;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Console\Command;
use Throwable;

/**
 * रोज़: हर workspace के connected WhatsApp accounts का health check
 * (token valid / expiry, permissions, account review, numbers की quality / limit / status)
 * + 30 दिन से पुराने API logs हटाना।
 */
class CheckWhatsAppAccounts extends Command
{
    protected $signature = 'whatsapp:check-accounts';

    protected $description = 'Health-check connected WhatsApp Business Accounts and prune old API logs';

    public function handle(WhatsAppConnectionService $connections, CurrentTenant $current): int
    {
        $accounts = WhatsappAccount::withoutTenantScope()->with('tenant')->whereNotNull('access_token')->get();
        $counts = ['ok' => 0, 'warning' => 0, 'error' => 0];

        foreach ($accounts as $account) {
            try {
                $counts[$current->runAs($account->tenant, fn () => $connections->healthCheck($account))]++;
            } catch (Throwable $e) {
                $this->warn("Workspace #{$account->tenant_id}: {$e->getMessage()}");
            }
        }

        $pruned = WhatsappApiLog::withoutTenantScope()->where('created_at', '<', now()->subDays(WhatsappApiLog::RETENTION_DAYS))->delete();

        $this->info("Checked {$accounts->count()} WhatsApp account(s): {$counts['ok']} healthy, {$counts['warning']} need attention, {$counts['error']} need reconnecting. Pruned {$pruned} old API log(s).");

        return self::SUCCESS;
    }
}
