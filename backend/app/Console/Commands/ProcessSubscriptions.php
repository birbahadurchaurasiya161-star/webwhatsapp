<?php

namespace App\Console\Commands;

use App\Services\Billing\SubscriptionService;
use Illuminate\Console\Command;

/**
 * हर घंटे: trial ख़त्म → Free, paid period ख़त्म → renewal request (past_due) या scheduled downgrade,
 * grace ख़त्म → Free, पुराने payment requests expire। docs/BILLING.md
 */
class ProcessSubscriptions extends Command
{
    protected $signature = 'billing:process';

    protected $description = 'Apply subscription lifecycle: trial end, renewals, grace period, scheduled downgrades';

    public function handle(SubscriptionService $subscriptions): int
    {
        $stats = $subscriptions->process();
        $this->info(collect($stats)->map(fn ($n, $k) => str_replace('_', ' ', $k).": {$n}")->implode(' · '));

        return self::SUCCESS;
    }
}
