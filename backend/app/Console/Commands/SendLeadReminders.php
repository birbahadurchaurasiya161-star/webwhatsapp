<?php

namespace App\Console\Commands;

use App\Enums\LeadStatus;
use App\Enums\TenantUserStatus;
use App\Models\Lead;
use App\Notifications\LeadFollowUpReminder;
use App\Services\Leads\LeadService;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Console\Command;
use Throwable;

/**
 * php artisan leads:send-reminders — scheduler हर मिनट चलाता है (routes/console.php)।
 *
 * जिन open leads का reminder_at आ गया और reminder अभी नहीं गया → assigned member (वरना बनाने वाले) को email,
 * timeline में "Reminder sent"। हर lead अपने tenant के context में (runAs) — activity सही tenant में लिखी जाती है।
 * Recipient उस business का active member न रहा हो तो email नहीं जाता।
 */
class SendLeadReminders extends Command
{
    protected $signature = 'leads:send-reminders';

    protected $description = 'Email follow-up reminders for leads that are due';

    public function handle(CurrentTenant $current, LeadService $leads): int
    {
        $sent = 0;
        $failed = 0;

        Lead::withoutTenantScope()
            ->with(['tenant', 'assignedUser', 'creator'])
            ->whereNotNull('reminder_at')
            ->where('reminder_at', '<=', now())
            ->whereNull('reminder_sent_at')
            ->whereIn('status', LeadStatus::openValues())
            ->chunkById(100, function ($batch) use ($current, $leads, &$sent, &$failed) {
                foreach ($batch as $lead) {
                    $current->runAs($lead->tenant, function () use ($lead, $leads, &$sent, &$failed) {
                        $to = $lead->reminderRecipient();
                        $isMember = $to && $to->memberships()
                            ->where('tenant_id', $lead->tenant_id)
                            ->where('status', TenantUserStatus::Active)
                            ->exists();

                        try {
                            if ($isMember) {
                                $to->notify(new LeadFollowUpReminder($lead, $lead->tenant->name, $lead->tenant->timezone ?: 'UTC'));
                                $sent++;
                            }
                            $leads->reminderSent($lead, $isMember ? $to : null);
                        } catch (Throwable $e) {
                            // अगली बार फिर कोशिश (reminder_sent_at नहीं लगा)
                            $failed++;
                            report($e);
                        }
                    });
                }
            });

        $this->info("Reminders sent: {$sent}".($failed ? ", failed: {$failed}" : ''));

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
