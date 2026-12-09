<?php

namespace App\Jobs;

use App\Models\InstagramMessage;
use App\Models\Tenant;
use App\Services\Instagram\InstagramMessagingService;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** CRM reply → Instagram Send API। Rate limit / network error → backoff के साथ फिर कोशिश। */
class SendInstagramMessage implements ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    /** @var list<int> */
    public array $backoff = [20, 60, 300];

    public function __construct(public int $tenantId, public int $messageId) {}

    public function handle(InstagramMessagingService $messaging, CurrentTenant $current): void
    {
        $tenant = Tenant::query()->find($this->tenantId);
        if (! $tenant) {
            return;
        }

        $current->runAs($tenant, function () use ($messaging): void {
            $message = InstagramMessage::query()->with('conversation.account')->find($this->messageId);
            if ($message && $message->status === 'queued') {
                $messaging->deliver($message);
            }
        });
    }

    public function failed(Throwable $e): void
    {
        InstagramMessage::withoutTenantScope()->whereKey($this->messageId)->where('status', 'queued')->update([
            'status' => 'failed',
            'error' => mb_substr($e->getMessage(), 0, 500),
        ]);
    }
}
