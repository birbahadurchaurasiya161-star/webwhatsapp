<?php

namespace App\Services\Billing;

use App\Enums\OrderStatus;
use App\Models\SubscriptionOrder;
use App\Models\SubscriptionPayment;
use App\Services\Billing\Gateways\WebsikhPay;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Subscription order का online payment (WebsikhPay UPI) — docs/BILLING.md "Online payment"।
 *
 * नियम:
 *  - हर "Pay" click = एक subscription_payments row (gateway order "{order number}-{4 chars}", उस समय का mode)।
 *  - Plan तभी active जब gateway की check-order-status API (server-to-server, उसी mode के token से) SUCCESS कहे
 *    और amount कम न हो। Browser redirect / callback body पर कभी भरोसा नहीं।
 *  - Activation हमेशा SubscriptionService::markPaid() से — manual confirm वाला ही रास्ता (invoice भी वहीं)।
 *  - पैसा आया पर activate नहीं कर सकते (कम amount / order बंद / दूसरी कोशिश पहले paid) → payment "review":
 *    super admin refund दर्ज करे या plan manually दे। पैसा कभी "गुम" नहीं दिखता।
 *  - Card / UPI details हमारे पास कभी नहीं आते — customer gateway के page पर pay करता है।
 */
class OnlinePayments
{
    public const GATEWAY = 'websikhpay';

    public function __construct(
        private readonly WebsikhPay $gateway,
        private readonly SubscriptionService $subscriptions,
    ) {}

    public function enabled(): bool
    {
        return $this->gateway->enabled();
    }

    public function mode(): string
    {
        return $this->gateway->mode();
    }

    /** Gateway पर payment link बनाओ → URL (customer वहाँ UPI से pay करेगा) */
    public function start(SubscriptionOrder $order, string $mobile, ?int $userId = null): SubscriptionPayment
    {
        $mode = $this->gateway->mode();
        if (! $this->gateway->enabled($mode)) {
            throw ValidationException::withMessages(['payment' => 'Online payment is not available right now. Please use the payment instructions.']);
        }
        if (! $order->isOpen()) {
            throw ValidationException::withMessages(['payment' => "This payment request is already {$this->statusLabel($order)}."]);
        }
        if ((float) $order->amount <= 0) {
            throw ValidationException::withMessages(['payment' => 'Nothing to pay for this request.']);
        }

        $payment = SubscriptionPayment::withoutTenantScope()->create([
            'tenant_id' => $order->tenant_id,
            'subscription_order_id' => $order->id,
            'gateway' => self::GATEWAY,
            'mode' => $mode,
            'gateway_order_id' => $order->number.'-'.Str::lower(Str::random(4)),
            'method' => 'upi',
            'amount' => $this->payableAmount($order),
            'currency' => $order->currency,
            'status' => 'created',
            'created_by' => $userId,
        ]);

        try {
            $link = $this->gateway->createOrder(
                $mode,
                $payment->gateway_order_id,
                $this->payableAmount($order),
                $mobile,
                config('saas.frontend_url').'/billing?payment='.$order->ulid,
                "{$order->number} {$order->plan?->name} ({$order->billing_cycle->value})",
            );
        } catch (RuntimeException $e) {
            Log::warning('websikhpay.create_failed', ['order' => $order->number, 'mode' => $mode, 'error' => $e->getMessage()]);
            $payment->forceFill(['status' => 'failed', 'failure_reason' => mb_substr('Could not start: '.$e->getMessage(), 0, 255)])->save();
            throw ValidationException::withMessages(['payment' => 'Could not start the online payment: '.$e->getMessage()]);
        }

        $payment->forceFill(['status' => 'pending'])->save();
        $order->forceFill(['gateway' => self::GATEWAY, 'gateway_order_id' => $payment->gateway_order_id])->save();
        $payment->setAttribute('payment_url', $link['payment_url']);

        return $payment;
    }

    /**
     * Gateway से असली status पूछो; SUCCESS + पूरा amount → plan active।
     *
     * @return 'paid'|'pending'|'failed'|'not_found'|'needs_review'
     */
    public function verify(SubscriptionOrder $order, ?SubscriptionPayment $payment = null): string
    {
        $payment ??= SubscriptionPayment::withoutTenantScope()->where('subscription_order_id', $order->id)
            ->where('gateway', self::GATEWAY)->latest('id')->first();
        if (! $payment || $payment->subscription_order_id !== $order->id) {
            return $order->status === OrderStatus::Paid ? 'paid' : 'not_found';
        }

        return $this->check($payment);
    }

    /** @return 'paid'|'pending'|'failed'|'not_found'|'needs_review' */
    public function check(SubscriptionPayment $payment): string
    {
        if ($payment->status === 'success') {
            return 'paid';
        }
        if ($payment->status === 'review') {
            return 'needs_review';
        }
        if ($payment->status === 'failed' && $payment->gateway_order_id === null) {
            return 'failed';
        }

        try {
            $result = $this->gateway->checkStatus((string) $payment->mode, (string) $payment->gateway_order_id);
        } catch (RuntimeException $e) {
            Log::warning('websikhpay.status_failed', ['payment' => $payment->gateway_order_id, 'error' => $e->getMessage()]);

            return 'pending';
        }
        $payment->forceFill(['last_checked_at' => now()])->save();

        if ($result['status'] === 'failed') {
            if ($payment->status !== 'failed') {
                $payment->forceFill(['status' => 'failed', 'failure_reason' => 'The payment failed or was cancelled at the gateway.'])->save();
            }

            return 'failed';
        }
        if ($result['status'] !== 'success') {
            return $result['status'];   // pending / not_found
        }

        return DB::transaction(function () use ($payment, $result) {
            $payment = SubscriptionPayment::withoutTenantScope()->lockForUpdate()->findOrFail($payment->id);
            if ($payment->status === 'success') {
                return 'paid';   // दूसरे request (webhook / verify) ने अभी-अभी संभाल लिया
            }
            $order = SubscriptionOrder::withoutTenantScope()->lockForUpdate()->findOrFail($payment->subscription_order_id);
            $utr = $result['utr'] ?? $payment->gateway_order_id;
            $expected = $this->payableAmount($order);

            if ($result['amount'] === null || $expected > $result['amount'] + 0.001) {
                return $this->review($payment, $utr, "Gateway reports {$result['amount']} but {$expected} was due — not activated.");
            }
            if ($order->status !== OrderStatus::Pending) {
                return $this->review($payment, $utr, $order->status === OrderStatus::Paid
                    ? 'This request was already paid by another payment — this one needs a refund.'
                    : "Paid after the request was {$order->status->value} — refund it or activate the plan manually.");
            }

            $this->subscriptions->markPaid($order, self::GATEWAY, $utr, null, now(), $payment);

            return 'paid';
        });
    }

    /** Callback में आया gateway order id → हमारी payment row (tenant scope के बिना; webhook पर login नहीं) */
    public function findPayment(string $gatewayOrderId): ?SubscriptionPayment
    {
        if (! preg_match('/^ORD-\d{4}-\d{6,}-[a-z0-9]{4}$/', $gatewayOrderId)) {
            return null;
        }

        return SubscriptionPayment::withoutTenantScope()->where('gateway', self::GATEWAY)
            ->where('gateway_order_id', $gatewayOrderId)->first();
    }

    /**
     * Webhook छूट जाए तो भी: खुली online कोशिशों का status पूछो (billing:process, हर घंटे)।
     *
     * @return int कितने payments success हुए
     */
    public function syncPending(): int
    {
        $paid = 0;
        SubscriptionPayment::withoutTenantScope()
            ->where('gateway', self::GATEWAY)
            ->whereIn('status', ['created', 'pending'])
            ->where('created_at', '>=', now()->subDays(2))
            ->orderBy('id')
            ->each(function (SubscriptionPayment $payment) use (&$paid) {
                if (! $this->gateway->enabled((string) $payment->mode)) {
                    return;
                }
                if ($this->check($payment) === 'paid') {
                    $paid++;
                }
            });

        // 2 दिन से पुरानी अधूरी कोशिशें: gateway 30 मिनट में order fail कर देता है
        SubscriptionPayment::withoutTenantScope()->where('gateway', self::GATEWAY)->whereIn('status', ['created', 'pending'])
            ->where('created_at', '<', now()->subDays(2))
            ->update(['status' => 'failed', 'failure_reason' => 'No payment was received at the gateway.', 'updated_at' => now()]);

        return $paid;
    }

    /** Gateway amount integer (₹) लेता है — paise हों तो ऊपर round, कभी कम नहीं */
    public function payableAmount(SubscriptionOrder $order): int
    {
        return (int) ceil(round((float) $order->amount, 2));
    }

    private function review(SubscriptionPayment $payment, string $utr, string $reason): string
    {
        Log::error('websikhpay.needs_review', ['payment' => $payment->gateway_order_id, 'reason' => $reason]);
        $payment->forceFill(['status' => 'review', 'reference' => $utr, 'paid_at' => now(), 'failure_reason' => mb_substr($reason, 0, 255)])->save();

        return 'needs_review';
    }

    private function statusLabel(SubscriptionOrder $order): string
    {
        return $order->status === OrderStatus::Pending ? OrderStatus::Expired->value : $order->status->value;
    }
}
