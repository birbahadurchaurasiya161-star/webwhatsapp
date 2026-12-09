<?php

namespace App\Jobs;

use App\Enums\WebhookEventStatus;
use App\Models\WebhookEvent;
use App\Models\WhatsappAccount;
use App\Models\WhatsappNumber;
use App\Services\WhatsApp\ProviderRegistry;
use App\Services\WhatsApp\WhatsAppWebhookProcessor;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * एक WhatsApp webhook change (webhook_events row) → सही workspace में process।
 *
 * Tenant mapping (frontend / payload पर भरोसा नहीं):
 *   entry.id (WABA ID) → उसी WABA को connect करने वाला एक ही workspace (waba_id platform-wide unique)
 *   metadata.phone_number_id → उसी WABA का number होना चाहिए, वरना ignore
 * फिर CurrentTenant::runAs() — सारी queries उसी tenant तक सीमित।
 *
 * Retry: exception पर queue 5 बार तक (backoff) दोबारा चलाता है; हर step idempotent
 * (wa_message_id unique, (wa_message_id, status) unique)। अंत में fail → status "failed" + error;
 * whatsapp:retry-webhooks / UI से फिर चलाया जा सकता है।
 */
class ProcessWhatsAppWebhook implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 60, 300, 900];

    public function __construct(public int $webhookEventId) {}

    public function handle(ProviderRegistry $providers, WhatsAppWebhookProcessor $processor, CurrentTenant $current): void
    {
        $event = WebhookEvent::query()->find($this->webhookEventId);
        if (! $event || in_array($event->status, [WebhookEventStatus::Processed, WebhookEventStatus::Ignored], true)) {
            return;
        }
        $event->forceFill(['status' => WebhookEventStatus::Processing, 'attempts' => min(255, $event->attempts + 1)])->save();

        $item = $event->payload ?? [];
        $wabaId = (string) ($item['waba_id'] ?? '');
        $field = (string) ($item['field'] ?? '');
        $value = is_array($item['value'] ?? null) ? $item['value'] : [];

        $account = $wabaId === '' ? null : WhatsappAccount::withoutTenantScope()->with('tenant')->where('waba_id', $wabaId)->first();
        if (! $account || ! $account->tenant) {
            $this->ignore($event, 'No workspace has connected this WhatsApp Business Account.');

            return;
        }

        $number = null;
        $phoneNumberId = (string) ($value['metadata']['phone_number_id'] ?? '');
        if ($phoneNumberId !== '') {
            $number = WhatsappNumber::withoutTenantScope()
                ->where('phone_number_id', $phoneNumberId)
                ->where('whatsapp_account_id', $account->id)
                ->first();
            if (! $number) {
                $event->forceFill(['tenant_id' => $account->tenant_id])->save();
                $this->ignore($event, 'This phone number is not connected in the workspace that owns the WABA.');

                return;
            }
        }

        // Failure भी सही workspace के logs में दिखे
        $event->forceFill(['tenant_id' => $account->tenant_id, 'whatsapp_number_id' => $number?->id])->save();

        $events = $providers->for($account)->parseWebhook([
            'object' => 'whatsapp_business_account',
            'entry' => [['id' => $wabaId, 'time' => $item['time'] ?? null, 'changes' => [['field' => $field, 'value' => $value]]]],
        ]);

        $summary = $current->runAs($account->tenant, fn () => $processor->process($account, $number, $events));

        // Data minimization: message text अब tenant की tables में — raw payload से हटाओ
        $event->forceFill([
            'status' => WebhookEventStatus::Processed,
            'payload' => ['waba_id' => $wabaId, 'field' => $field, 'phone_number_id' => $phoneNumberId ?: null, 'result' => $summary],
            'error' => null,
            'processed_at' => now(),
        ])->save();
    }

    public function failed(Throwable $e): void
    {
        WebhookEvent::query()->whereKey($this->webhookEventId)->update([
            'status' => WebhookEventStatus::Failed->value,
            'error' => mb_substr($e->getMessage(), 0, 1000),
        ]);
    }

    private function ignore(WebhookEvent $event, string $reason): void
    {
        $item = $event->payload ?? [];
        $event->forceFill([
            'status' => WebhookEventStatus::Ignored,
            'payload' => ['waba_id' => $item['waba_id'] ?? null, 'field' => $item['field'] ?? null],
            'error' => $reason,
            'processed_at' => now(),
        ])->save();
    }
}
