<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Api\V1\Tenant\BillingController;
use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\SubscriptionPayment;
use App\Services\Billing\Gateways\WebsikhPay;
use App\Services\Billing\Invoices;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Super Admin: सारे payments (gateway + manual), refund tracking, invoices (docs/BILLING.md)।
 *
 * Refund: WebsikhPay में refund API नहीं — refund gateway / bank से बाहर किया जाता है और यहाँ
 * उसका status (pending → processed / failed) + reference दर्ज होता है। हम खुद पैसा नहीं लौटाते, न "refunded" दिखाते जब तक admin reference न डाले।
 */
class BillingPaymentController extends Controller
{
    public function index(Request $request, WebsikhPay $gateway): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in(SubscriptionPayment::STATUSES)],
            'refund_status' => ['nullable', Rule::in(SubscriptionPayment::REFUND_STATUSES)],
            'mode' => ['nullable', Rule::in(['test', 'live', 'manual'])],
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $payments = SubscriptionPayment::withoutTenantScope()
            ->with(['order:id,number', 'tenant:id,ulid,name,email', 'invoice:id,ulid,number,subscription_payment_id'])
            ->when($data['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($data['refund_status'] ?? null, fn ($q, $s) => $q->where('refund_status', $s))
            ->when($data['mode'] ?? null, fn ($q, $m) => $m === 'manual' ? $q->where('gateway', 'manual') : $q->where('mode', $m))
            ->when($data['search'] ?? null, fn ($q, $term) => $q->where(fn ($q) => $q
                ->where('gateway_order_id', 'like', "%{$term}%")
                ->orWhere('reference', 'like', "%{$term}%")
                ->orWhereHas('order', fn ($o) => $o->where('number', 'like', "%{$term}%"))
                ->orWhereHas('tenant', fn ($t) => $t->where('name', 'like', "%{$term}%"))))
            ->latest('id')
            ->paginate(25);

        $mode = $gateway->mode();

        return response()->json([
            'data' => collect($payments->items())->map(fn (SubscriptionPayment $p) => [
                ...BillingController::presentPayment($p),
                'gateway_order_id' => $p->gateway_order_id,
                'tenant' => $p->tenant ? ['id' => $p->tenant->ulid, 'name' => $p->tenant->name, 'email' => $p->tenant->email] : null,
                'invoice' => $p->invoice ? ['id' => $p->invoice->ulid, 'number' => $p->invoice->number] : null,
            ]),
            'meta' => ['current_page' => $payments->currentPage(), 'last_page' => $payments->lastPage(), 'total' => $payments->total(),
                'from' => $payments->firstItem(), 'to' => $payments->lastItem()],
            // कोई token / secret नहीं — सिर्फ़ चालू है या क्यों नहीं
            'gateway' => [
                'name' => 'WebsikhPay (UPI)',
                'mode' => $mode,
                'enabled' => $gateway->enabled($mode),
                'problem' => $gateway->configError($mode),
                'callback_url' => route('api.v1.webhooks.websikhpay'),
            ],
        ]);
    }

    /** Refund का status दर्ज करो (pending → processed / failed) */
    public function refund(Request $request, string $payment): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['pending', 'processed', 'failed'])],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'reference' => ['required_if:status,processed', 'nullable', 'string', 'min:3', 'max:191'],
            'reason' => ['required', 'string', 'min:3', 'max:255'],
        ], ['reference.required_if' => 'Enter the refund reference (UTR / bank reference) once the money is sent back.']);

        $model = DB::transaction(function () use ($payment, $data, $request) {
            $p = SubscriptionPayment::withoutTenantScope()->where('ulid', $payment)->lockForUpdate()->firstOrFail();
            if (! in_array($p->status, ['success', 'review'], true)) {
                throw ValidationException::withMessages(['status' => 'Only received payments can be refunded.']);
            }
            if ($p->refund_status === 'processed') {
                throw ValidationException::withMessages(['status' => 'This payment has already been refunded.']);
            }
            if ((float) $data['amount'] > (float) $p->amount) {
                throw ValidationException::withMessages(['amount' => 'The refund cannot be more than the payment ('.$p->amount.').']);
            }
            $old = ['refund_status' => $p->refund_status, 'refunded_amount' => (float) $p->refunded_amount];
            $p->forceFill([
                'refund_status' => $data['status'],
                'refunded_amount' => $data['amount'],
                'refund_reference' => $data['reference'] ?? $p->refund_reference,
                'refund_reason' => $data['reason'],
                'refund_requested_at' => $p->refund_requested_at ?? now(),
                'refunded_at' => $data['status'] === 'processed' ? now() : null,
                'refund_updated_by' => $request->user()->getKey(),
            ])->save();
            Audit::record($request, 'admin.billing.refund_'.$data['status'], $p, $p->tenant_id, $old,
                ['refund_status' => $data['status'], 'refunded_amount' => (float) $data['amount'], 'reference' => $data['reference'] ?? null]);

            return $p;
        });

        return response()->json(['message' => match ($data['status']) {
            'processed' => 'Refund recorded as processed.',
            'failed' => 'Refund marked as failed.',
            default => 'Refund marked as pending.',
        }, 'data' => BillingController::presentPayment($model->load('order'))]);
    }

    public function invoicePdf(string $invoice, Invoices $invoices): Response
    {
        return $invoices->pdf(Invoice::withoutTenantScope()->where('ulid', $invoice)->firstOrFail());
    }
}
