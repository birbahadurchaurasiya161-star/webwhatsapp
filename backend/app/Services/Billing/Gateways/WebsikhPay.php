<?php

namespace App\Services\Billing\Gateways;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * WebsikhPay UPI gateway का HTTP client (docs/BILLING.md → Online payment)।
 * Gateway की अपनी docs (dashboard → API Details) के अनुसार:
 *
 *  POST {base}/api/create-order        form: user_token, customer_mobile, amount, order_id, redirect_url, remark1, remark2
 *                                      → {status: true, result: {orderId, payment_url}}   (order 30 मिनट में fail)
 *  POST {base}/api/check-order-status  form: user_token, order_id
 *                                      → {result: {status: SUCCESS|PENDING|FAILURE, amount, utr}} · 404 = order नहीं मिला
 *
 * Callback (webhook) पर signature नहीं होता — "paid" का फ़ैसला हमेशा checkStatus() से (server-to-server)।
 * Gateway में refund API और sandbox नहीं: test mode = अलग test instance / merchant (जैसे local http://localhost:8095)।
 */
class WebsikhPay
{
    /** Config का current mode (नए payments इसी से) */
    public function mode(): string
    {
        return config('services.websikhpay.mode') === 'live' ? 'live' : 'test';
    }

    /** Mode चालू है? token + URL हों; test production में नहीं; live सिर्फ़ https */
    public function enabled(?string $mode = null): bool
    {
        return $this->configError($mode) === null;
    }

    /** Super admin को दिखाने लायक कारण कि online payment क्यों बंद है (secret नहीं) */
    public function configError(?string $mode = null): ?string
    {
        $mode ??= $this->mode();
        if ($this->baseUrl($mode) === '' || $this->token($mode) === '') {
            return "WebsikhPay {$mode} mode is not configured (WEBSIKHPAY_".strtoupper($mode).'_BASE_URL / _USER_TOKEN).';
        }
        if ($mode === 'test' && app()->isProduction()) {
            return 'Test mode is not allowed when APP_ENV is production. Set WEBSIKHPAY_MODE=live.';
        }
        if ($mode === 'live' && ! str_starts_with($this->baseUrl($mode), 'https://')) {
            return 'Live mode needs an https:// gateway URL.';
        }

        return null;
    }

    /**
     * @return array{payment_url: string}
     */
    public function createOrder(string $mode, string $gatewayOrderId, int $amount, string $mobile, string $redirectUrl, string $remark): array
    {
        $body = $this->post($mode, '/api/create-order', [
            'customer_mobile' => $mobile,
            'amount' => $amount,
            'order_id' => $gatewayOrderId,
            'redirect_url' => $redirectUrl,
            'remark1' => mb_substr($remark, 0, 100),
            'remark2' => 'webwhatsapp',
            // Gateway इसे पढ़ता है (इस्तेमाल नहीं) — न भेजें तो PHP warning JSON तोड़ सकती है
            'route' => '1',
        ]);

        $url = $body['result']['payment_url'] ?? null;
        if (($body['status'] ?? false) !== true || ! is_string($url) || ! preg_match('#^https?://#', $url)) {
            throw new RuntimeException((string) ($body['message'] ?? 'The payment gateway did not return a payment link.'));
        }

        return ['payment_url' => $url];
    }

    /**
     * @return array{status: 'success'|'pending'|'failed'|'not_found', amount: float|null, utr: string|null}
     */
    public function checkStatus(string $mode, string $gatewayOrderId): array
    {
        $body = $this->post($mode, '/api/check-order-status', ['order_id' => $gatewayOrderId]);
        $result = is_array($body['result'] ?? null) ? $body['result'] : [];
        $raw = strtoupper((string) ($result['status'] ?? $result['txnStatus'] ?? ''));

        $status = match (true) {
            $raw === 'SUCCESS' => 'success',
            in_array($raw, ['FAILURE', 'FAILED'], true) => 'failed',
            $raw === 'PENDING' => 'pending',
            default => 'not_found',
        };

        $utr = $result['utr'] ?? null;

        return [
            'status' => $status,
            'amount' => isset($result['amount']) && is_numeric($result['amount']) ? (float) $result['amount'] : null,
            'utr' => is_scalar($utr) && trim((string) $utr) !== '' ? mb_substr(trim((string) $utr), 0, 100) : null,
        ];
    }

    /**
     * @param  array<string, scalar>  $data
     * @return array<string, mixed>
     */
    private function post(string $mode, string $path, array $data): array
    {
        if (! $this->enabled($mode)) {
            throw new RuntimeException('Online payment is not configured.');
        }

        try {
            $response = $this->http()->asForm()->post($this->baseUrl($mode).$path, ['user_token' => $this->token($mode)] + $data);
        } catch (ConnectionException) {
            throw new RuntimeException('The payment gateway could not be reached. Please try again.');
        }

        $body = $response->json();
        if (! is_array($body)) {
            throw new RuntimeException('The payment gateway sent an invalid response.');
        }
        // 401 / 403 (गलत token, account ban / lock) — status पूछने पर भी "not found" न मान लें
        if (in_array($response->status(), [401, 403], true)) {
            throw new RuntimeException((string) ($body['message'] ?? 'The payment gateway refused the request.'));
        }

        return $body;
    }

    private function http(): PendingRequest
    {
        return Http::acceptJson()
            ->timeout((int) config('services.websikhpay.timeout', 20))
            ->connectTimeout(10);
    }

    private function baseUrl(string $mode): string
    {
        return rtrim((string) config("services.websikhpay.{$mode}.base_url"), '/');
    }

    private function token(string $mode): string
    {
        return (string) config("services.websikhpay.{$mode}.user_token");
    }
}
