<?php

namespace App\Services\Leads;

use App\Models\Lead;
use App\Models\Tenant;
use App\Services\Contacts\ContactExporter;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\Eloquent\Builder;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Leads → CSV (stream)। ContactExporter की तरह: tenant पहले से पकड़ा जाता है,
 * formula injection से बचाव (ContactExporter::safe), UTF-8 BOM।
 */
class LeadExporter
{
    public const HEADERS = ['Name', 'Mobile', 'Email', 'Company', 'Requirement', 'Status', 'Source', 'UTM source', 'UTM medium', 'UTM campaign', 'Assigned to', 'Value', 'Follow-up', 'Created at'];

    /** @param  Builder<Lead>  $query */
    public function download(Builder $query, Tenant $tenant): StreamedResponse
    {
        $timezone = $tenant->timezone ?: 'UTC';
        $query->where($query->getModel()->qualifyColumn('tenant_id'), $tenant->getKey());

        return response()->streamDownload(fn () => app(CurrentTenant::class)->runAs(
            $tenant,
            fn () => $this->write($query, $timezone),
        ), 'leads-'.now($timezone)->format('Y-m-d').'.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    /** @param  Builder<Lead>  $query */
    private function write(Builder $query, string $timezone): void
    {
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, self::HEADERS, escape: '');

        foreach ($query->lazy(500) as $lead) {
            fputcsv($out, [
                ContactExporter::safe($lead->name),
                $lead->phone,
                ContactExporter::safe($lead->email),
                ContactExporter::safe($lead->company),
                ContactExporter::safe($lead->requirement),
                $lead->status?->label(),
                ContactExporter::safe($lead->source?->name),
                ContactExporter::safe($lead->utm_source),
                ContactExporter::safe($lead->utm_medium),
                ContactExporter::safe($lead->utm_campaign),
                ContactExporter::safe($lead->assignedUser?->name),
                $lead->value,
                $lead->follow_up_at?->setTimezone($timezone)->format('Y-m-d H:i'),
                $lead->created_at?->setTimezone($timezone)->format('Y-m-d H:i'),
            ], escape: '');
        }

        fclose($out);
    }
}
