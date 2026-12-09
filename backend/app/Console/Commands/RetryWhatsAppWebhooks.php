<?php

namespace App\Console\Commands;

use App\Enums\WebhookEventStatus;
use App\Enums\WebhookSource;
use App\Jobs\ProcessWhatsAppWebhook;
use App\Models\WebhookEvent;
use Illuminate\Console\Command;

/**
 * WhatsApp webhook retry system (queue के अपने 5 retries के बाद की परत):
 *  - "failed" events (MAX_ATTEMPTS से कम) और 15 मिनट से अटके received / processing events दोबारा queue में
 *  - --id=… से कोई खास event
 *  - 30 दिन पुराने processed / ignored events हटाओ (failed जाँच के लिए रहते हैं)
 */
class RetryWhatsAppWebhooks extends Command
{
    public const MAX_ATTEMPTS = 15;

    protected $signature = 'whatsapp:retry-webhooks {--id=* : Retry only these webhook event IDs}';

    protected $description = 'Re-queue failed or stuck WhatsApp webhook events and prune old ones';

    public function handle(): int
    {
        $base = fn () => WebhookEvent::query()->where('source', WebhookSource::Meta->value)->where('event_type', 'like', 'whatsapp.%');

        $ids = $this->option('id')
            ? $base()->whereIn('id', $this->option('id'))->whereNotIn('status', [WebhookEventStatus::Processed->value])->pluck('id')
            : $base()->where('attempts', '<', self::MAX_ATTEMPTS)->where(fn ($q) => $q
                ->where('status', WebhookEventStatus::Failed->value)
                ->orWhere(fn ($q) => $q->whereIn('status', [WebhookEventStatus::Received->value, WebhookEventStatus::Processing->value])
                    ->where('received_at', '<', now()->subMinutes(15))))
                ->orderBy('id')->limit(500)->pluck('id');

        foreach ($ids as $id) {
            WebhookEvent::query()->whereKey($id)->update(['status' => WebhookEventStatus::Received->value]);
            rescue(function () use ($id): void {
                ProcessWhatsAppWebhook::dispatch((int) $id);   // PendingDispatch statement के अंत में dispatch होता है — closure के अंदर ही
            }, report: false);
        }

        $pruned = $base()->whereIn('status', [WebhookEventStatus::Processed->value, WebhookEventStatus::Ignored->value])
            ->where('received_at', '<', now()->subDays(30))->delete();

        $this->info("Re-queued {$ids->count()} WhatsApp webhook event(s). Pruned {$pruned} old event(s).");

        return self::SUCCESS;
    }
}
