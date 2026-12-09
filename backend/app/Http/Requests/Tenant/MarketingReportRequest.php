<?php

namespace App\Http\Requests\Tenant;

use App\Support\Tenancy\TenantPermissions;

/**
 * GET /api/v1/reports/marketing?from=&to= (और export / campaign-leads)
 * Dates / range नियम DashboardRequest जैसे (business timezone, default 30 दिन, max 366)। Permission: reports.view।
 */
class MarketingReportRequest extends DashboardRequest
{
    public function authorize(): bool
    {
        return app(TenantPermissions::class)->has($this->user(), 'reports.view');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'format' => ['sometimes', 'in:csv,pdf'],
            'source' => ['nullable', 'string', 'max:150'],
            'campaign' => ['nullable', 'string', 'max:150'],
        ];
    }
}
