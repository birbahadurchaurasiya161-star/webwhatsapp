<?php

namespace App\Services\Reports;

use App\Services\Contacts\ContactExporter;
use Barryvdh\DomPDF\Facade\Pdf;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Marketing report → CSV (हर section अलग block में) या PDF (dompdf)।
 * दोनों में वही numbers जो screen पर (MarketingReport::build) — कोई अलग हिसाब नहीं।
 * CSV: UTF-8 BOM (Excel में ₹ / हिंदी नाम सही), formula injection से बचाव (ContactExporter::safe)।
 */
class MarketingReportExporter
{
    public const CHANNEL_LABELS = [
        'facebook' => 'Facebook',
        'instagram' => 'Instagram',
        'youtube' => 'YouTube',
        'google_ads' => 'Google Ads',
        'website' => 'Website',
        'whatsapp' => 'WhatsApp',
        'other' => 'Other',
    ];

    /** @param  array<string, mixed>  $report */
    public function csv(array $report): StreamedResponse
    {
        return response()->streamDownload(function () use ($report) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            foreach ($this->sections($report) as [$title, $headers, $rows]) {
                fputcsv($out, [$title], escape: '');
                fputcsv($out, $headers, escape: '');
                foreach ($rows as $row) {
                    fputcsv($out, array_map(fn ($v) => is_string($v) ? ContactExporter::safe($v) : $v, $row), escape: '');
                }
                fputcsv($out, [], escape: '');
            }
            fclose($out);
        }, $this->filename($report, 'csv'), [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    /** @param  array<string, mixed>  $report */
    public function pdf(array $report, string $business): Response
    {
        return Pdf::loadView('reports.marketing', [
            'report' => $report,
            'business' => $business,
            'sections' => $this->sections($report),
        ])->setOption('isFontSubsettingEnabled', true)->setPaper('a4', 'landscape')->download($this->filename($report, 'pdf'));
    }

    /** @param  array<string, mixed>  $report */
    private function filename(array $report, string $ext): string
    {
        return "marketing-report-{$report['range']['from']}-to-{$report['range']['to']}.{$ext}";
    }

    /**
     * [title, headers, rows][] — CSV और PDF दोनों यही इस्तेमाल करते हैं
     *
     * @param  array<string, mixed>  $report
     * @return list<array{0: string, 1: list<string>, 2: list<list<mixed>>}>
     */
    public function sections(array $report): array
    {
        $m = ['Leads', 'Converted', 'Lost', 'Open', 'Conversion rate %', 'Converted value'];
        $vals = fn (array $r) => [$r['leads'], $r['converted'], $r['lost'], $r['open'], $r['conversion_rate'] ?? '', $r['converted_value']];
        $named = fn (array $rows) => array_map(fn ($r) => [$r['name'], ...$vals($r)], $rows);
        $s = $report['summary'];
        $fb = $report['facebook'];
        $ig = $report['instagram'];
        $yt = $report['youtube'];

        $sections = [
            ["Marketing report {$report['range']['from']} to {$report['range']['to']} ({$report['range']['timezone']})", ['Metric', 'This period', 'Previous period'], [
                ['Leads', $s['leads'], $s['previous']['leads']],
                ['Converted', $s['converted'], $s['previous']['converted']],
                ['Conversion rate %', $s['conversion_rate'] ?? '', $s['previous']['conversion_rate'] ?? ''],
                ['Converted value', $s['converted_value'], ''],
            ]],
            ['Channel comparison', ['Channel', ...$m, 'Share %'], array_map(
                fn ($r) => [self::CHANNEL_LABELS[$r['channel']] ?? $r['channel'], ...$vals($r), $r['share'] ?? ''],
                $report['channels'],
            )],
            ['Lead source comparison', ['Source', ...$m, 'Share %'], array_map(fn ($r) => [$r['name'], ...$vals($r), $r['share'] ?? ''], $report['sources'])],
            ['Facebook Lead Ads — overview', ['Group', ...$m], [
                ['All Facebook lead ads', ...$vals($fb['totals'])],
                ['Paid', ...$vals($fb['paid'])],
                ['Organic', ...$vals($fb['organic'])],
                ['Placement: Facebook', ...$vals($fb['platforms']['facebook'])],
                ['Placement: Instagram', ...$vals($fb['platforms']['instagram'])],
            ]],
            ['Facebook campaigns', ['Campaign', ...$m], $named($fb['campaigns'])],
            ['Facebook ad sets', ['Ad set', ...$m], $named($fb['adsets'])],
            ['Facebook ads', ['Ad', ...$m], $named($fb['ads'])],
            ['Facebook lead forms', ['Form', ...$m], $named($fb['forms'])],
            ['Instagram — overview', ['Group', ...$m], [
                ['Leads from Instagram DMs', ...$vals($ig['dm_leads'])],
                ['DM leads from ads', ...$vals($ig['from_ads'])],
                ['DM leads, organic', ...$vals($ig['organic'])],
                ['Lead ads shown on Instagram', ...$vals($ig['lead_ads'])],
            ]],
            ['Instagram conversations', ['Metric', 'Value'], [
                ['New conversations', $ig['conversations']['started']],
                ['New conversations from ads', $ig['conversations']['from_ads']],
            ]],
            ['Instagram ads (from DM referrals)', ['Ad', ...$m], $named($ig['ads'])],
            ['YouTube tracking links', ['Link', 'Video', 'Campaign', 'Clicks', ...$m, 'Click to lead %'], array_map(
                fn ($r) => [$r['name'], $r['video_title'] ?? '', $r['campaign'] ?? '', $r['clicks'], ...$vals($r), $r['click_to_lead_rate'] ?? ''],
                $yt['links'],
            )],
            ['YouTube campaigns', ['Campaign', 'Links', 'Clicks', ...$m, 'Click to lead %'], array_map(
                fn ($r) => [$r['name'], $r['links'], $r['clicks'], ...$vals($r), $r['click_to_lead_rate'] ?? ''],
                $yt['campaigns'],
            )],
            ['UTM campaigns', ['UTM source', 'UTM medium', 'UTM campaign', ...$m, 'First lead', 'Last lead'], array_map(
                fn ($r) => [$r['source'] ?? '', $r['medium'] ?? '', $r['campaign'] ?? '', ...$vals($r), substr((string) $r['first_lead_at'], 0, 10), substr((string) $r['last_lead_at'], 0, 10)],
                $report['campaigns']['rows'],
            )],
            [$report['daily']['bucket'] === 'week' ? 'Week-wise leads (week starting)' : 'Date-wise leads', ['Date', 'Leads', 'Converted', ...array_values(self::CHANNEL_LABELS)], array_map(
                fn ($p) => [$p['date'], $p['leads'], $p['converted'], ...array_map(fn ($c) => $p[$c], array_keys(self::CHANNEL_LABELS))],
                $report['daily']['points'],
            )],
            ['Not available (never estimated)', ['Platform', 'Metrics'], [
                ['Facebook', implode(', ', $report['not_available']['facebook'])],
                ['Instagram', implode(', ', $report['not_available']['instagram'])],
                ['YouTube', implode(', ', $report['not_available']['youtube'])],
                ['Why', $report['not_available']['reason']],
            ]],
        ];

        return $sections;
    }
}
