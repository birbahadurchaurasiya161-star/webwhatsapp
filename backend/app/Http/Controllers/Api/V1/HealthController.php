<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Throwable;

/**
 * GET /api/v1/health
 *
 * Backend की "सेहत" जाँचता है: Database, Redis, Cache और Mail setting ठीक हैं या नहीं।
 * - सब ठीक   → HTTP 200, status = "ok"
 * - कुछ खराब → HTTP 503, status = "degraded"
 *
 * Production में monitoring tools (UptimeRobot आदि) इसी URL को बार-बार check करेंगे।
 */
class HealthController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $checks = [
            'database' => $this->check(fn () => DB::connection()->select('SELECT 1')),
            'redis' => $this->check(fn () => Redis::connection()->ping()),
            'cache' => $this->check(function () {
                $key = 'health-check:'.Str::random(8);
                Cache::put($key, 'ok', 10);
                $value = Cache::pull($key);

                if ($value !== 'ok') {
                    throw new \RuntimeException('Cache read/write mismatch.');
                }
            }),
            // Production में log/array mailer = emails असल में नहीं जाते → fail
            'mail' => $this->check(function () {
                $mailer = config('mail.default');
                if (app()->isProduction() && in_array($mailer, ['log', 'array'], true)) {
                    throw new \RuntimeException("Mailer \"{$mailer}\" does not deliver emails in production.");
                }
            }),
        ];

        $healthy = collect($checks)->every(fn (array $check) => $check['status'] === 'ok');

        return response()->json([
            'status' => $healthy ? 'ok' : 'degraded',
            'app' => config('app.name'),
            'timestamp' => now()->toIso8601String(),
            'checks' => $checks,
        ], $healthy ? 200 : 503);
    }

    /**
     * एक check चलाता है और उसका नतीजा + लगा समय (ms) लौटाता है।
     * Error की details सिर्फ़ debug mode में दिखती हैं, ताकि production में अंदर की जानकारी लीक न हो।
     */
    private function check(callable $callback): array
    {
        $start = microtime(true);

        try {
            $callback();

            return [
                'status' => 'ok',
                'time_ms' => round((microtime(true) - $start) * 1000, 2),
            ];
        } catch (Throwable $e) {
            report($e);

            return array_filter([
                'status' => 'fail',
                'time_ms' => round((microtime(true) - $start) * 1000, 2),
                'error' => config('app.debug') ? $e->getMessage() : null,
            ], fn ($value) => $value !== null);
        }
    }
}
