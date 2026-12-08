<?php

namespace App\Services\Contacts;

use App\Models\Contact;
use App\Models\Tenant;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\Eloquent\Builder;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Contacts → CSV download (stream — हज़ारों rows पर भी memory कम)।
 *
 * Excel formula injection से बचाव: =, +, -, @, tab से शुरू होने वाली cell के आगे ' लगता है
 * (वरना कोई contact का नाम "=HYPERLINK(...)" रखकर export खोलने वाले को निशाना बना सकता है)।
 * Phone (E.164, '+' से शुरू) इसमें नहीं — वह हमेशा validated format में होता है।
 */
class ContactExporter
{
    public const HEADERS = ['Name', 'Mobile', 'Email', 'Company', 'Address', 'Opt-in status', 'Source', 'Created at'];

    /**
     * Stream callback request के बाद भी चल सकता है (जब tenant context साफ़ हो चुका हो) —
     * इसलिए tenant यहीं पकड़ते हैं: callback उसी tenant में चलता है + query पर साफ़ tenant_id शर्त।
     *
     * @param  Builder<Contact>  $query
     */
    public function download(Builder $query, Tenant $tenant): StreamedResponse
    {
        $timezone = $tenant->timezone ?: 'UTC';
        $filename = 'contacts-'.now($timezone)->format('Y-m-d').'.csv';
        $query->where($query->getModel()->qualifyColumn('tenant_id'), $tenant->getKey());

        return response()->streamDownload(fn () => app(CurrentTenant::class)->runAs(
            $tenant,
            fn () => $this->write($query, $timezone),
        ), $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    /** @param  Builder<Contact>  $query */
    private function write(Builder $query, string $timezone): void
    {
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");                 // UTF-8 BOM — Excel में हिंदी नाम सही दिखें
        fputcsv($out, self::HEADERS, escape: '');

        foreach ($query->cursor() as $contact) {
            fputcsv($out, [
                self::safe($contact->name),
                $contact->phone,
                self::safe($contact->email),
                self::safe($contact->company),
                self::safe($contact->address),
                $contact->opt_in_status?->value,
                self::safe($contact->source),
                $contact->created_at?->setTimezone($timezone)->format('Y-m-d H:i'),
            ], escape: '');
        }

        fclose($out);
    }

    public static function safe(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return $value;
        }

        return in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }
}
