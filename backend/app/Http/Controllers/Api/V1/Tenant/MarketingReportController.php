<?php

namespace App\Http\Controllers\Api\V1\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\MarketingReportRequest;
use App\Services\Reports\MarketingReport;
use App\Services\Reports\MarketingReportExporter;
use App\Support\Audit;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Marketing campaign analytics (Step 31) — permission reports.view (owner / admin / manager)।
 *
 *  GET /reports/marketing?from=&to=                              → पूरी report (JSON)
 *  GET /reports/marketing/campaign-leads?source=&campaign=&from=&to= → एक UTM campaign की leads
 *  GET /reports/marketing/export?format=csv|pdf&from=&to=        → download (audit log में दर्ज)
 *
 * Tenant: route 'tenant' middleware + TenantScope; frontend से आया tenant_id कभी इस्तेमाल नहीं होता।
 */
class MarketingReportController extends Controller
{
    public function __construct(private readonly MarketingReport $report) {}

    public function show(MarketingReportRequest $request): JsonResponse
    {
        [$from, $to] = $request->range();

        return response()->json(['data' => $this->report->build($request->user(), $from, $to, $request->timezone())]);
    }

    public function campaignLeads(MarketingReportRequest $request): JsonResponse
    {
        [$from, $to] = $request->range();
        $blank = fn (?string $v) => $v === null || $v === '' ? null : $v;

        return response()->json(['data' => $this->report->campaignLeads(
            $request->user(),
            $from,
            $to,
            $blank($request->validated('source')),
            $blank($request->validated('campaign')),
        )]);
    }

    public function export(MarketingReportRequest $request, MarketingReportExporter $exporter, CurrentTenant $tenant): Response
    {
        [$from, $to] = $request->range();
        $format = $request->validated('format') ?? 'csv';
        $report = $this->report->build($request->user(), $from, $to, $request->timezone());

        Audit::record($request, 'reports.marketing_exported', null, $tenant->id(), null, [
            'format' => $format,
            'from' => $report['range']['from'],
            'to' => $report['range']['to'],
        ]);

        return $format === 'pdf'
            ? $exporter->pdf($report, (string) $tenant->get()?->name)
            : $exporter->csv($report);
    }
}
