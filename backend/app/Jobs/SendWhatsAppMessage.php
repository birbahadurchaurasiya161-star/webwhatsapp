<?php

namespace App\Jobs;

use App\Enums\MessageStatus;
use App\Models\Message;
use App\Models\Tenant;
use App\Services\WhatsApp\WhatsAppMessagingService;
use App\Services\WhatsApp\WhatsAppProviderException;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * एक queued WhatsApp message → Cloud API।
 *  - Rate limit / Meta outage / network (retryable) → backoff के साथ दोबारा (4 कोशिशें)
 *  - बाकी errors (policy, recipient, invalid, auth) → तुरंत "failed" + Meta का साफ़ कारण; auth → reconnect notice
 */
class SendWhatsAppMessage implements ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    /** @var list<int> */
    public array $backoff = [15, 60, 300];

    public function __construct(public int $tenantId, public int $messageId) {}

    public function handle(WhatsAppMessagingService $messaging, CurrentTenant $current): void
    {
        $tenant = Tenant::query()->find($this->tenantId);
        if (! $tenant) {
            return;
        }

        $current->runAs($tenant, function () use ($messaging): void {
            $message = Message::query()->find($this->messageId);
            if (! $message || $message->status !== MessageStatus::Queued) {
                return;
            }

            try {
                $messaging->deliver($message);
            } catch (WhatsAppProviderException $e) {
                if ($e->isRetryable() && $this->attempts() < $this->tries) {
                    throw $e;
                }
                $messaging->markFailed($message, $e->providerCode ? (string) $e->providerCode : null, $e->getMessage(), $e);
            }
        });
    }

    public function failed(Throwable $e): void
    {
        Message::withoutTenantScope()->whereKey($this->messageId)->where('status', MessageStatus::Queued->value)->update([
            'status' => MessageStatus::Failed->value,
            'failed_at' => now(),
            'error_message' => $e instanceof WhatsAppProviderException ? mb_substr($e->getMessage(), 0, 500) : 'The message could not be sent. Please try again.',
        ]);
    }
}
