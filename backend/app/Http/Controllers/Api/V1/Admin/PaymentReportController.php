<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\SubscriptionPayment;
use App\Services\Contacts\ContactExporter;
use App\Support\Audit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Super Admin → Reports: payment / revenue report — सिर्फ़ असली पैसा।
 *
 * - Collected = status success वाले payments (paid_at range में): manual + gateway live mode। Test mode कभी नहीं गिना जाता।
 * - Refunded = processed refunds (refunded_at range में)। Net = Collected − Refunded।
 * - "Under review" पैसा आया है पर plan पर लागू नहीं — अलग दिखता है, revenue में नहीं।
 * Timezone: Asia/Kolkata (INR business) — महीने भारतीय समय से।
 */
class PaymentReportController extends Controller
{
    private const TZ = 'Asia/Kolkata';

    private const METHODS = ['upi' => 'UPI', 'bank_transfer' => 'Bank transfer', 'cash' => 'Cash', 'cheque' => 'Cheque', 'other' => 'Other'];

    public function show(Request $request): JsonResponse
    {
        [$from, $to] = $this->range($request);

        $paid = $this->real()->where('status', 'success')->whereBetween('paid_at', [$from, $to])
            ->with('order:id,subscription_plan_id,kind,billing_cycle', 'order.plan:id,name', 'tenant:id,ulid,name')
            ->get(['id', 'tenant_id', 'subscription_order_id', 'gateway', 'method', 'amount', 'paid_at']);
        $refunds = $this->real()->where('refund_status', 'processed')->whereBetween('refunded_at', [$from, $to])
            ->get(['id', 'refunded_amount', 'refunded_at']);

        $collected = (float) $paid->sum('amount');
        $refunded = (float) $refunds->sum('refunded_amount');

        return response()->json(['data' => [
            'range' => ['from' => $from->toIso8601String(), 'to' => $to->toIso8601String(), 'timezone' => self::TZ],
            'currency' => 'INR',
            'totals' => [
                'collected' => $collected,
                'refunded' => $refunded,
                'net' => round($collected - $refunded, 2),
                'payments' => $paid->count(),
                'average' => $paid->count() ? round($collected / $paid->count(), 2) : 0,
                'failed' => $this->real()->where('status', 'failed')->whereBetween('created_at', [$from, $to])->count(),
                'review' => ['count' => $this->real()->where('status', 'review')->count(), 'amount' => (float) $this->real()->where('status', 'review')->sum('amount')],
                'refunds_pending' => ['count' => $this->real()->where('refund_status', 'pending')->count(), 'amount' => (float) $this->real()->where('refund_status', 'pending')->sum('refunded_amount')],
                'test_payments_excluded' => SubscriptionPayment::withoutTenantScope()->where('mode', 'test')->where('status', 'success')->whereBetween('paid_at', [$from, $to])->count(),
            ],
            'by_month' => $this->byMonth($paid, $refunds, $from, $to),
            'by_plan' => $this->group($paid, fn ($p) => $p->order?->plan?->name ?? 'Unknown plan'),
            'by_method' => $this->group($paid, fn ($p) => $p->gateway === 'websikhpay' ? 'UPI (WebsikhPay)' : (self::METHODS[$p->method] ?? ucfirst((string) $p->method)).' (manual)'),
            'by_kind' => $this->group($paid, fn ($p) => ucfirst((string) ($p->order?->kind?->value ?? $p->order?->kind ?? 'unknown'))),
            'top_businesses' => $paid->groupBy('tenant_id')->map(fn (Collection $g) => [
                'id' => $g->first()->tenant?->ulid, 'name' => $g->first()->tenant?->name ?? '—',
                'amount' => (float) $g->sum('amount'), 'payments' => $g->count(),
            ])->sortByDesc('amount')->take(5)->values(),
        ]]);
    }

    /** CSV: range के सारे payment attempts (live + manual), हर status — accountant / reconciliation के लिए */
    public function export(Request $request): StreamedResponse
    {
        [$from, $to] = $this->range($request);
        Audit::record($request, 'admin.reports.payments_exported', null, null, null, ['from' => $from->toDateString(), 'to' => $to->toDateString()]);

        $query = $this->real()->whereBetween('created_at', [$from, $to])
            ->with('order:id,number,subscription_plan_id,billing_cycle,kind', 'order.plan:id,name', 'tenant:id,name,email', 'invoice:id,subscription_payment_id,number')
            ->orderBy('id');

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // Excel में ₹ / Hindi नाम सही दिखें
            fputcsv($out, ['Created', 'Paid on', 'Request', 'Business', 'Business email', 'Plan', 'Cycle', 'Kind', 'Gateway', 'Mode', 'Method',
                'Amount', 'Currency', 'Status', 'Reference (UTR)', 'Failure reason', 'Refund status', 'Refunded amount', 'Refund reference', 'Invoice']);
            $query->chunk(500, function ($rows) use ($out) {
                foreach ($rows as $p) {
                    fputcsv($out, array_map(fn ($v) => is_string($v) ? ContactExporter::safe($v) : $v, [
                        $p->created_at?->timezone(self::TZ)->format('Y-m-d H:i'),
                        $p->paid_at?->timezone(self::TZ)->format('Y-m-d H:i'),
                        $p->order?->number, $p->tenant?->name, $p->tenant?->email, $p->order?->plan?->name,
                        $p->order?->billing_cycle?->value, $p->order?->kind?->value ?? null,
                        $p->gateway, $p->mode ?? 'manual', $p->method,
                        (string) $p->amount, $p->currency, $p->status, $p->reference, $p->failure_reason,
                        $p->refund_status, (string) $p->refunded_amount, $p->refund_reference, $p->invoice?->number,
                    ]));
                }
            });
            fclose($out);
        }, sprintf('payments-%s-to-%s.csv', $from->toDateString(), $to->toDateString()), ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Manual + gateway live — test mode बाहर */
    private function real(): Builder
    {
        return SubscriptionPayment::withoutTenantScope()->where(fn ($q) => $q->where('gateway', 'manual')->orWhere('mode', 'live'));
    }

    /** @return array{0: Carbon, 1: Carbon} */
    private function range(Request $request): array
    {
        $data = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $from = isset($data['from']) ? Carbon::parse($data['from'], self::TZ)->startOfDay() : now(self::TZ)->subMonths(11)->startOfMonth();
        $to = isset($data['to']) ? Carbon::parse($data['to'], self::TZ)->endOfDay() : now(self::TZ)->endOfDay();
        if ($from->diffInDays($to) > 731) {
            abort(422, 'Choose a range of two years or less.');
        }

        return [$from->utc(), $to->utc()];
    }

    /** @return list<array{label: string, amount: float, payments: int}> */
    private function group(Collection $paid, callable $key): array
    {
        return $paid->groupBy($key)->map(fn (Collection $g, $label) => ['label' => (string) $label, 'amount' => (float) $g->sum('amount'), 'payments' => $g->count()])
            ->sortByDesc('amount')->values()->all();
    }

    /** हर महीना (खाली महीने भी 0 के साथ) */
    private function byMonth(Collection $paid, Collection $refunds, Carbon $from, Carbon $to): array
    {
        $months = [];
        $cursor = $from->copy()->timezone(self::TZ)->startOfMonth();
        $end = $to->copy()->timezone(self::TZ);
        while ($cursor->lte($end)) {
            $months[$cursor->format('Y-m')] = ['month' => $cursor->format('Y-m'), 'collected' => 0.0, 'refunded' => 0.0, 'net' => 0.0, 'payments' => 0];
            $cursor->addMonth();
        }
        foreach ($paid as $p) {
            $m = $p->paid_at->copy()->timezone(self::TZ)->format('Y-m');
            if (isset($months[$m])) {
                $months[$m]['collected'] += (float) $p->amount;
                $months[$m]['payments']++;
            }
        }
        foreach ($refunds as $r) {
            $m = $r->refunded_at->copy()->timezone(self::TZ)->format('Y-m');
            if (isset($months[$m])) {
                $months[$m]['refunded'] += (float) $r->refunded_amount;
            }
        }

        return array_values(array_map(fn ($row) => [...$row, 'net' => round($row['collected'] - $row['refunded'], 2)], $months));
    }
}
