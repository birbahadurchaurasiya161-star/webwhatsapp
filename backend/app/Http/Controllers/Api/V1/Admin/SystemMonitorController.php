<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\WebhookEventStatus;
use App\Http\Controllers\Controller;
use App\Models\SubscriptionPayment;
use App\Models\WebhookEvent;
use App\Models\WhatsappApiLog;
use App\Support\Audit;
use App\Support\Monitoring\LogReader;
use App\Support\Monitoring\SecretMasker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\Rule;

/**
 * Super Admin → System: health checks, error monitoring, logs, failed jobs (docs/SUPER-ADMIN.md)।
 * सब कुछ असली (DB / queue / log file / scheduler heartbeat) — जो पता नहीं, वह "unknown" दिखता है, अंदाज़ा नहीं।
 * Logs और exceptions में secrets mask होते हैं।
 */
class SystemMonitorController extends Controller
{
    public const HEARTBEAT_KEY = 'monitor:scheduler_heartbeat';

    public function overview(LogReader $logs): JsonResponse
    {
        $day = now()->subDay();
        $week = now()->subDays(7);

        return response()->json(['data' => [
            'checks' => $this->checks($logs),
            'errors' => [
                'log_errors_24h' => $logs->errorCount(24),
                'failed_jobs_total' => DB::table('failed_jobs')->count(),
                'failed_jobs_24h' => DB::table('failed_jobs')->where('failed_at', '>=', $day)->count(),
                'webhooks_failed_24h' => WebhookEvent::query()->where('status', WebhookEventStatus::Failed)->where('received_at', '>=', $day)->count(),
                'webhooks_invalid_signature_24h' => WebhookEvent::query()->where('signature_valid', false)->where('received_at', '>=', $day)->count(),
                'whatsapp_api_errors_24h' => WhatsappApiLog::withoutTenantScope()->where('success', false)->where('created_at', '>=', $day)->count(),
                'payments_failed_7d' => SubscriptionPayment::withoutTenantScope()->where('status', 'failed')->where('created_at', '>=', $week)->count(),
                'payments_review' => SubscriptionPayment::withoutTenantScope()->where('status', 'review')->count(),
            ],
            'recent_webhook_failures' => WebhookEvent::query()->with('tenant:id,ulid,name')
                ->where(fn ($q) => $q->where('status', WebhookEventStatus::Failed)->orWhere('signature_valid', false))
                ->latest('id')->limit(10)->get()
                ->map(fn (WebhookEvent $e) => [
                    'id' => $e->id, 'source' => $e->source?->value ?? $e->source, 'event_type' => $e->event_type,
                    'status' => $e->status?->value, 'signature_valid' => (bool) $e->signature_valid,
                    'attempts' => (int) $e->attempts, 'error' => SecretMasker::mask(mb_strimwidth((string) $e->error, 0, 500, '…')),
                    'tenant' => $e->tenant ? ['id' => $e->tenant->ulid, 'name' => $e->tenant->name] : null,
                    'received_at' => $e->received_at?->toIso8601String(),
                ]),
            'recent_api_errors' => WhatsappApiLog::withoutTenantScope()->with('tenant:id,ulid,name')
                ->where('success', false)->latest('id')->limit(10)->get()
                ->map(fn (WhatsappApiLog $l) => [
                    'id' => $l->id, 'operation' => $l->operation, 'http_status' => $l->http_status,
                    'error_kind' => $l->error_kind, 'error_code' => $l->error_code,
                    'error_message' => SecretMasker::mask(mb_strimwidth((string) $l->error_message, 0, 300, '…')),
                    'tenant' => $l->tenant ? ['id' => $l->tenant->ulid, 'name' => $l->tenant->name] : null,
                    'created_at' => $l->created_at?->toIso8601String(),
                ]),
            'generated_at' => now()->toIso8601String(),
        ]]);
    }

    public function logs(Request $request, LogReader $logs): JsonResponse
    {
        $data = $request->validate([
            'level' => ['nullable', Rule::in(array_map('strtolower', LogReader::LEVELS))],
            'search' => ['nullable', 'string', 'max:100'],
        ]);
        $result = $logs->entries($data['level'] ?? 'warning', $data['search'] ?? null, 100);

        return response()->json([
            'data' => $result['entries'],
            'meta' => [
                'file' => $result['file'] ? basename($result['file']['path']) : null,
                'size' => $result['file']['size'] ?? 0,
                'modified_at' => $result['file']['modified_at'] ?? null,
                'scanned_bytes' => $result['scanned_bytes'],
                'truncated' => $result['truncated'],
            ],
        ]);
    }

    public function failedJobs(): JsonResponse
    {
        $jobs = DB::table('failed_jobs')->orderByDesc('id')->paginate(20);

        return response()->json([
            'data' => collect($jobs->items())->map(function ($job) {
                $payload = json_decode((string) $job->payload, true) ?: [];

                return [
                    'id' => $job->uuid,
                    'job' => class_basename((string) ($payload['displayName'] ?? 'Unknown')),
                    'queue' => $job->queue,
                    'connection' => $job->connection,
                    'attempts' => $payload['attempts'] ?? null,
                    'exception' => SecretMasker::mask(mb_strimwidth(strtok((string) $job->exception, "\n") ?: '', 0, 500, '…')),
                    'failed_at' => Carbon::parse($job->failed_at)->toIso8601String(),
                ];
            }),
            'meta' => ['current_page' => $jobs->currentPage(), 'last_page' => $jobs->lastPage(), 'total' => $jobs->total(),
                'from' => $jobs->firstItem(), 'to' => $jobs->lastItem()],
        ]);
    }

    public function retryJob(Request $request, string $uuid): JsonResponse
    {
        $job = DB::table('failed_jobs')->where('uuid', $uuid)->firstOrFail();
        Artisan::call('queue:retry', ['id' => [$uuid]]);
        Audit::record($request, 'admin.system.job_retried', null, null, null, ['uuid' => $uuid, 'queue' => $job->queue]);

        return response()->json(['message' => 'The job was sent back to the queue.']);
    }

    public function forgetJob(Request $request, string $uuid): JsonResponse
    {
        $job = DB::table('failed_jobs')->where('uuid', $uuid)->firstOrFail();
        DB::table('failed_jobs')->where('uuid', $uuid)->delete();
        Audit::record($request, 'admin.system.job_deleted', null, null, null, ['uuid' => $uuid, 'queue' => $job->queue]);

        return response()->json(['message' => 'The failed job was removed.']);
    }

    /** @return list<array{key: string, label: string, status: string, detail: string}> */
    private function checks(LogReader $logs): array
    {
        $checks = [];
        $add = function (string $key, string $label, string $status, string $detail) use (&$checks) {
            $checks[] = compact('key', 'label', 'status', 'detail');
        };

        try {
            $start = microtime(true);
            DB::select('select 1');
            $add('database', 'Database', 'ok', sprintf('Connected (%s, %d ms)', DB::connection()->getDriverName(), (microtime(true) - $start) * 1000));
        } catch (\Throwable $e) {
            $add('database', 'Database', 'error', 'Cannot connect: '.SecretMasker::mask($e->getMessage()));
        }

        try {
            // String token — Redis numbers को string में लौटाता है
            $token = bin2hex(random_bytes(8));
            Cache::put('monitor:probe', $token, 10);
            $add('cache', 'Cache', Cache::get('monitor:probe') === $token ? 'ok' : 'error', 'Driver: '.config('cache.default'));
        } catch (\Throwable $e) {
            $add('cache', 'Cache', 'error', SecretMasker::mask($e->getMessage()));
        }

        try {
            $size = Queue::size();
            $add('queue', 'Queue', $size > 1000 ? 'warning' : 'ok', sprintf('Driver: %s · %d job(s) waiting', config('queue.default'), $size));
        } catch (\Throwable $e) {
            $add('queue', 'Queue', 'error', 'Cannot reach the queue ('.config('queue.default').'): '.SecretMasker::mask($e->getMessage()));
        }

        $beat = Cache::get(self::HEARTBEAT_KEY);
        if (! $beat) {
            $add('scheduler', 'Scheduler', 'warning', 'No heartbeat recorded yet. Run `php artisan schedule:work` (local) or the cron entry (server).');
        } else {
            $age = Carbon::parse($beat)->diffInMinutes(now());
            $add('scheduler', 'Scheduler', $age > 5 ? 'error' : 'ok', 'Last run '.Carbon::parse($beat)->diffForHumans());
        }

        $failed = DB::table('failed_jobs')->count();
        $add('failed_jobs', 'Failed jobs', $failed > 0 ? 'warning' : 'ok', $failed > 0 ? "{$failed} failed job(s) need attention" : 'None');

        $writable = is_writable(storage_path('app')) && is_writable(storage_path('logs'));
        $add('storage', 'Storage', $writable ? 'ok' : 'error', $writable ? 'storage/ is writable' : 'storage/app or storage/logs is not writable');

        $free = @disk_free_space(storage_path());
        if ($free !== false) {
            $gb = $free / 1024 ** 3;
            $add('disk', 'Disk space', $gb < 1 ? 'error' : ($gb < 5 ? 'warning' : 'ok'), sprintf('%.1f GB free', $gb));
        }

        $prod = app()->isProduction();
        $add('debug', 'Debug mode', $prod && config('app.debug') ? 'error' : 'ok', config('app.debug') ? 'On'.($prod ? ' — turn off in production' : '') : 'Off');
        $mail = (string) config('mail.default');
        $add('mail', 'Mail', $prod && in_array($mail, ['log', 'array'], true) ? 'warning' : 'ok', "Driver: {$mail}");

        $file = $logs->file();
        $add('log_file', 'Log file', $file && $file['size'] > 200 * 1024 ** 2 ? 'warning' : 'ok',
            $file ? sprintf('%s · %.1f MB', basename($file['path']), $file['size'] / 1024 ** 2) : 'No log file yet');

        return $checks;
    }
}
