<?php

namespace App\Jobs;

use App\Models\FacebookLeadForm;
use App\Models\Tenant;
use App\Services\Meta\FacebookConnectionService;
use App\Services\Meta\FacebookLeadImporter;
use App\Services\Meta\MetaGraph;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * "Import recent leads" — form की हाल की leads Graph से (GET /{form_id}/leads)।
 * काम आता है: पहली बार जोड़ने पर, या token टूटने के दौरान छूटी leads लाने में।
 * Duplicate नहीं बनतीं (leads.external_id unique + importer के नियम)।
 */
class ImportFacebookFormLeads implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 120;

    /** एक बार में अधिकतम (50 × 4 पन्ने) */
    private const MAX_PAGES = 4;

    public function __construct(public int $tenantId, public int $formId) {}

    public function handle(MetaGraph $graph, FacebookLeadImporter $importer, FacebookConnectionService $connections, CurrentTenant $current): void
    {
        $tenant = Tenant::query()->find($this->tenantId);
        if (! $tenant) {
            return;
        }

        $current->runAs($tenant, function () use ($graph, $importer, $connections): void {
            $form = FacebookLeadForm::query()->with('page')->find($this->formId);
            if (! $form || ! $form->page?->isUsable()) {
                return;
            }

            $leads = $connections->guard($form->page, fn () => $graph->paginate(
                "{$form->form_id}/leads",
                ['fields' => FacebookLeadImporter::FIELDS, 'limit' => 50],
                $form->page->access_token,
                self::MAX_PAGES,
            ));

            // पुरानी पहले → timeline / "duplicate" का क्रम सही रहे
            foreach (array_reverse($leads) as $lead) {
                $importer->import($form->page, $form, $lead);
            }

            $form->forceFill(['last_synced_at' => now()])->save();
        });
    }
}
