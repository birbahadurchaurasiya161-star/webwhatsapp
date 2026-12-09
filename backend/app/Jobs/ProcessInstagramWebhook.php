<?php

namespace App\Jobs;

use App\Enums\WebhookEventStatus;
use App\Models\InstagramAccount;
use App\Models\WebhookEvent;
use App\Services\Instagram\InstagramMessagingService;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Instagram webhook entry → हर उस workspace में जिसने यह Instagram account जोड़ा है (runAs = tenant isolation)।
 * Retry सुरक्षित: messages (conversation, mid) unique। Processing के बाद payload से message text हटा दिया जाता है
 * (data minimization — असली data अब tenant की tables में)।
 */
class ProcessInstagramWebhook implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [30, 120, 600, 1800];

    public function __construct(public int $webhookEventId) {}

    public function handle(InstagramMessagingService $messaging, CurrentTenant $current): void
    {
        $event = WebhookEvent::query()->find($this->webhookEventId);
        if (! $event || $event->status === WebhookEventStatus::Processed) {
            return;
        }
        $event->forceFill(['status' => WebhookEventStatus::Processing, 'attempts' => $event->attempts + 1])->save();

        $entry = $event->payload ?? [];
        $accounts = InstagramAccount::withoutTenantScope()
            ->with('tenant')
            ->where('ig_user_id', (string) ($entry['id'] ?? ''))
            ->where('is_subscribed', true)
            ->get();

        if ($accounts->isEmpty()) {
            $event->forceFill(['status' => WebhookEventStatus::Ignored, 'payload' => ['id' => $entry['id'] ?? null], 'error' => 'No workspace has connected this Instagram account.', 'processed_at' => now()])->save();

            return;
        }

        foreach ($accounts as $account) {
            $current->runAs($account->tenant, function () use ($account, $entry, $messaging): void {
                foreach ($entry['messaging'] ?? [] as $item) {
                    $messaging->handle($account->fresh(), $item);
                }
            });
        }

        $event->forceFill([
            'tenant_id' => $accounts->first()->tenant_id,
            'status' => WebhookEventStatus::Processed,
            'payload' => ['id' => $entry['id'] ?? null, 'events' => count($entry['messaging'] ?? [])],
            'processed_at' => now(),
        ])->save();
    }

    public function failed(Throwable $e): void
    {
        WebhookEvent::query()->whereKey($this->webhookEventId)->update([
            'status' => WebhookEventStatus::Failed,
            'error' => mb_substr($e->getMessage(), 0, 1000),
        ]);
    }
}
