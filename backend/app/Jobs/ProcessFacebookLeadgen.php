<?php

namespace App\Jobs;

use App\Enums\WebhookEventStatus;
use App\Models\FacebookPage;
use App\Models\WebhookEvent;
use App\Services\Meta\FacebookConnectionService;
use App\Services\Meta\FacebookLeadImporter;
use App\Services\Meta\MetaGraph;
use App\Services\Meta\MetaGraphException;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Meta "leadgen" webhook event → हर उस workspace में lead जिसने यह page subscribe किया है।
 *
 * Webhook में lead का data नहीं आता — सिर्फ़ leadgen_id; असली data Page token से Graph API से।
 * हर tenant अपने context (runAs) में: TenantScope + BelongsToTenant → data दूसरे business में जा ही नहीं सकता।
 * Transient Graph error → retry (backoff); token error → page "Reconnect required", retry नहीं।
 */
class ProcessFacebookLeadgen implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [30, 120, 600, 1800];

    public function __construct(public int $webhookEventId) {}

    public function handle(MetaGraph $graph, FacebookLeadImporter $importer, FacebookConnectionService $connections, CurrentTenant $current): void
    {
        $event = WebhookEvent::query()->find($this->webhookEventId);
        if (! $event || $event->status === WebhookEventStatus::Processed) {
            return;
        }
        $event->forceFill(['status' => WebhookEventStatus::Processing, 'attempts' => $event->attempts + 1])->save();

        $value = $event->payload;
        $pages = FacebookPage::withoutTenantScope()
            ->with('tenant')
            ->where('page_id', (string) ($value['page_id'] ?? ''))
            ->where('is_subscribed', true)
            ->get();

        if ($pages->isEmpty()) {
            $event->forceFill(['status' => WebhookEventStatus::Ignored, 'error' => 'No workspace has subscribed this page.', 'processed_at' => now()])->save();

            return;
        }

        $results = [];
        foreach ($pages as $page) {
            $results[] = $current->runAs($page->tenant, function () use ($page, $value, $graph, $importer, $connections): string {
                $page->refresh();
                if (! $page->isUsable()) {
                    return 'page_needs_reconnect';
                }

                $form = $connections->formFor($page, (string) ($value['form_id'] ?? ''));
                if (! $form->is_enabled) {
                    return 'form_disabled';
                }

                try {
                    $lead = $graph->get((string) $value['leadgen_id'], ['fields' => FacebookLeadImporter::FIELDS], $page->access_token);
                } catch (MetaGraphException $e) {
                    if ($e->isTransient()) {
                        throw $e;   // queue retry
                    }
                    try {
                        $connections->guard($page, fn () => throw $e);
                    } catch (ValidationException) {
                    }

                    return 'graph_error: '.$e->getMessage();
                }

                return $importer->import($page, $form, $lead);
            });
        }

        $event->forceFill([
            'tenant_id' => $pages->first()->tenant_id,
            'status' => WebhookEventStatus::Processed,
            'error' => collect($results)->reject(fn ($r) => in_array($r, ['created', 'duplicate', 'exists'], true))->implode('; ') ?: null,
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
