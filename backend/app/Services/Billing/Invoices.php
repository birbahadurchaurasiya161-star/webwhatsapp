<?php

namespace App\Services\Billing;

use App\Models\Invoice;
use App\Models\Subscription;
use App\Models\SubscriptionOrder;
use App\Models\SubscriptionPayment;
use App\Models\Tenant;
use App\Support\SystemSettings;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;

/**
 * Confirmed payment → invoice (docs/BILLING.md "Invoices")।
 *
 *  - Number बिना gap के, financial year (अप्रैल–मार्च) में: INV/2026-27/000001; test mode: TEST/2026-27/000001
 *  - Seller (platform) और buyer (workspace) details उस समय की snapshot — बाद के बदलाव पुराने invoice पर नहीं
 *  - GST नहीं जोड़ा जाता (tax rate configured नहीं) — GSTIN हो तो सिर्फ़ दिखता है; title "Invoice", "Tax Invoice" नहीं
 *  - SubscriptionService::markPaid() के transaction के अंदर बुलाया जाता है
 */
class Invoices
{
    public function __construct(private readonly SystemSettings $settings) {}

    public function issue(SubscriptionOrder $order, SubscriptionPayment $payment, Subscription $period): Invoice
    {
        if ($existing = Invoice::withoutTenantScope()->where('subscription_order_id', $order->id)->first()) {
            return $existing;   // एक order = एक invoice
        }

        $tenant = Tenant::query()->findOrFail($order->tenant_id);
        $issuedAt = now();
        $series = $payment->mode === 'test' ? 'TEST' : 'INV';
        $fy = $this->financialYear($issuedAt);
        $plan = $order->plan;

        $attributes = [
            'tenant_id' => $tenant->id,
            'subscription_order_id' => $order->id,
            'subscription_payment_id' => $payment->id,
            'series' => $series,
            'year' => $fy,
            'mode' => $payment->mode === 'test' ? 'test' : 'live',
            'issued_at' => $issuedAt,
            'seller' => $this->seller(),
            'buyer' => array_filter([
                'name' => $tenant->name,
                'email' => $tenant->email,
                'phone' => $tenant->phone,
                'workspace' => $tenant->slug,
            ]),
            'items' => [[
                'description' => "{$plan?->name} plan — ".($order->billing_cycle->value === 'yearly' ? 'yearly' : 'monthly').' subscription'
                    .($order->kind->value === 'renewal' ? ' (renewal)' : ''),
                'period_start' => $period->current_period_start?->toDateString(),
                'period_end' => $period->current_period_end?->toDateString(),
                'amount' => (string) $order->plan_price,
            ]],
            'subtotal' => $order->plan_price,
            'credit' => $order->credit,
            'total' => $order->amount,
            'currency' => $order->currency,
        ];

        // Gapless sequence: उसी series + year की आख़िरी row lock; दुर्लभ टकराव पर दोबारा
        for ($attempt = 1; ; $attempt++) {
            $next = (int) Invoice::withoutTenantScope()->where('series', $series)->where('year', $fy)->lockForUpdate()->max('sequence') + 1;
            try {
                return Invoice::withoutTenantScope()->create($attributes + [
                    'sequence' => $next,
                    'number' => sprintf('%s/%d-%02d/%06d', $series, $fy, ($fy + 1) % 100, $next),
                ]);
            } catch (UniqueConstraintViolationException $e) {
                if ($attempt >= 3) {
                    throw $e;
                }
            }
        }
    }

    public function pdf(Invoice $invoice): Response
    {
        $invoice->loadMissing(['payment', 'order']);

        return Pdf::loadView('billing.invoice', ['invoice' => $invoice])
            ->setOption('isFontSubsettingEnabled', true)
            ->setPaper('a4')
            ->download(str_replace('/', '-', $invoice->number).'.pdf');
    }

    /** भारत का financial year: अप्रैल से — 10 Jan 2027 → 2026 */
    public function financialYear(Carbon $date): int
    {
        return $date->month >= 4 ? $date->year : $date->year - 1;
    }

    /** @return array<string, string> */
    private function seller(): array
    {
        $s = $this->settings;

        return array_filter([
            'name' => (string) ($s->get('invoice_seller_name') ?: $s->get('platform_name')),
            'address' => (string) $s->get('invoice_seller_address'),
            'gstin' => (string) $s->get('invoice_gstin'),
            'email' => (string) $s->get('support_email'),
        ]);
    }
}
