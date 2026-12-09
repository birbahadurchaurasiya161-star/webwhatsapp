<?php

namespace App\Services\WhatsApp;

use App\Models\WhatsappApiLog;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Provider API calls → whatsapp_api_logs (current tenant)।
 *  - Context (operation + account) caller देता है: during('health_check', $account->id, fn () => …)
 *  - सिर्फ़ path लिखा जाता है — query (client_secret, code, appsecret_proof) और tokens कभी नहीं
 *  - सफल message sends log नहीं होते (बहुत ज़्यादा); उनकी errors होती हैं
 *  - Logging fail हो तो असली काम नहीं रुकता
 */
class WhatsAppApiLogger
{
    private ?string $operation = null;

    private ?int $accountId = null;

    public function __construct(private readonly CurrentTenant $tenant) {}

    /**
     * @template T
     *
     * @param  callable(): T  $fn
     * @return T
     */
    public function during(string $operation, ?int $accountId, callable $fn): mixed
    {
        [$prevOp, $prevAcc] = [$this->operation, $this->accountId];
        [$this->operation, $this->accountId] = [$operation, $accountId];

        try {
            return $fn();
        } finally {
            [$this->operation, $this->accountId] = [$prevOp, $prevAcc];
        }
    }

    public function record(string $method, string $url, ?int $status, int $durationMs, ?WhatsAppProviderException $error = null, ?string $fbtraceId = null): void
    {
        $tenantId = $this->tenant->id();
        $path = $this->path($url);
        if ($tenantId === null || ($error === null && $this->operation === null && str_ends_with($path, '/messages'))) {
            return;
        }

        try {
            WhatsappApiLog::query()->create([
                'tenant_id' => $tenantId,
                'whatsapp_account_id' => $this->accountId,
                'operation' => $this->operation ?? 'api',
                'method' => strtoupper($method),
                'endpoint' => mb_substr($path, 0, 255),
                'http_status' => $status,
                'success' => $error === null,
                'error_kind' => $error?->kind,
                'error_code' => $error?->providerCode,
                'error_message' => $error ? mb_substr($error->getMessage().($error->details ? ' — '.$error->details : ''), 0, 500) : null,
                'fbtrace_id' => $fbtraceId ? mb_substr($fbtraceId, 0, 64) : null,
                'duration_ms' => $durationMs,
                'created_at' => now(),
            ]);
        } catch (Throwable $e) {
            Log::warning('WhatsApp API log write failed: '.$e->getMessage());
        }
    }

    /** https://graph.facebook.com/v23.0/123/phone_numbers?x=y → v23.0/123/phone_numbers ; media host → host + path */
    private function path(string $url): string
    {
        $parts = parse_url($url);
        $path = ltrim((string) ($parts['path'] ?? ''), '/');

        return str_contains((string) ($parts['host'] ?? ''), 'graph.') ? $path : ($parts['host'] ?? '').'/'.$path;
    }
}
