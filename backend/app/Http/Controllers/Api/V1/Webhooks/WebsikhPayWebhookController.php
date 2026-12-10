<?php

namespace App\Http\Controllers\Api\V1\Webhooks;

use App\Http\Controllers\Controller;
use App\Services\Billing\OnlinePayments;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * WebsikhPay callback — POST (form) order_id, status, amount, remark1 … Public route, कोई login नहीं।
 *
 * Gateway callback पर signature नहीं भेजता, इसलिए "verification" = body का status कभी नहीं माना जाता:
 * order_id से अपनी payment row ढूँढकर उसी mode के token से gateway की check-order-status API से असली status।
 * अनजान order_id → कुछ नहीं। Response हमेशा 200 (gateway बार-बार retry न करे; अंदर का हाल बाहर न जाए)।
 */
class WebsikhPayWebhookController extends Controller
{
    public function __invoke(Request $request, OnlinePayments $online): JsonResponse
    {
        $gatewayOrderId = trim((string) $request->input('order_id', ''));
        $payment = $gatewayOrderId !== '' ? $online->findPayment($gatewayOrderId) : null;

        if ($payment && ! in_array($payment->status, ['success', 'review'], true)) {
            $result = $online->check($payment);

            if (in_array($result, ['paid', 'needs_review'], true)) {
                Audit::record($request, $result === 'paid' ? 'billing.online_payment_paid' : 'billing.online_payment_review',
                    $payment->order, $payment->tenant_id, null,
                    ['gateway_order_id' => $gatewayOrderId, 'mode' => $payment->mode, 'via' => 'webhook']);
            }
        }

        return response()->json(['status' => 'ok']);
    }
}
