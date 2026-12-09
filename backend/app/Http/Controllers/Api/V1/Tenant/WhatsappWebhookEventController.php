<?php

namespace App\Http\Controllers\Api\V1\Tenant;

use App\Enums\WebhookEventStatus;
use App\Enums\WebhookSource;
use App\Http\Controllers\Controller;
use App\Jobs\ProcessWhatsAppWebhook;
use App\Models\WebhookEvent;
use App\Models\WhatsappAccount;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Current workspace के WhatsApp webhook events (failure logs + retry)।
 * webhook_events पर tenant scope नहीं (आते समय tenant पता नहीं) — इसलिए यहाँ हर query में tenant_id खुद।
 *
 *  GET  /whatsapp-webhook-events?status=failed     (whatsapp.manage)
 *  POST /whatsapp-webhook-events/{id}/retry        failed event दोबारा queue में (whatsapp.manage)
 */
class WhatsappWebhookEventController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('manage', WhatsappAccount::class);
        $status = $request->query('status');

        $events = $this->query()
            ->when(in_array($status, WebhookEventStatus::values(), true), fn ($q) => $q->where('status', $status))
            ->latest('id')
            ->limit(100)
            ->get();

        $counts = $this->query()->where('received_at', '>=', now()->subDay())
            ->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        return response()->json([
            'data' => $events->map(fn (WebhookEvent $e) => [
                'id' => $e->id,
                'type' => str_replace('whatsapp.', '', (string) $e->event_type),
                'status' => $e->status->value,
                'attempts' => $e->attempts,
                'error' => $e->error,
                'result' => $e->status === WebhookEventStatus::Processed ? ($e->payload['result'] ?? null) : null,
                'received_at' => $e->received_at?->toIso8601String(),
                'processed_at' => $e->processed_at?->toIso8601String(),
            ]),
            'meta' => [
                'last_24h' => $counts,
                'last_received_at' => $this->query()->latest('id')->first()?->received_at?->toIso8601String(),
            ],
        ]);
    }

    public function retry(int $id): JsonResponse
    {
        Gate::authorize('manage', WhatsappAccount::class);
        $event = $this->query()->whereKey($id)->firstOrFail();
        abort_unless($event->status === WebhookEventStatus::Failed, 422, 'Only failed events can be retried.');

        $event->forceFill(['status' => WebhookEventStatus::Received, 'error' => null])->save();
        rescue(function () use ($event): void {
            ProcessWhatsAppWebhook::dispatch($event->id);
        }, report: true);

        $event->refresh();

        return response()->json([
            'message' => $event->status === WebhookEventStatus::Failed ? 'Retry failed again: '.$event->error : 'Webhook event queued for processing again.',
            'tone' => $event->status === WebhookEventStatus::Failed ? 'error' : 'success',
            'status' => $event->status->value,
        ]);
    }

    /** @return Builder<WebhookEvent> */
    private function query(): Builder
    {
        return WebhookEvent::query()
            ->where('tenant_id', app(CurrentTenant::class)->id())
            ->where('source', WebhookSource::Meta->value)
            ->where('event_type', 'like', 'whatsapp.%');
    }
}
