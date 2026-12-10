<?php

namespace App\Console\Commands;

use App\Http\Controllers\Api\V1\Admin\SystemMonitorController;
use App\Services\Billing\Gateways\WebsikhPay;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/**
 * Deploy से पहले / बाद: production settings की जाँच (docs/DEPLOYMENT.md)।
 * सिर्फ़ पढ़ता है, कुछ नहीं बदलता। कोई secret print नहीं होता — सिर्फ़ "set / not set"।
 * FAIL हो तो exit code 1 (CI / deploy script रुक जाए)।
 */
class ProductionCheck extends Command
{
    protected $signature = 'app:production-check';

    protected $description = 'Check that this server is configured safely for production';

    /** @var list<array{0: string, 1: string, 2: string}> */
    private array $rows = [];

    public function handle(WebsikhPay $gateway): int
    {
        $https = fn (?string $url) => is_string($url) && str_starts_with($url, 'https://');

        $this->check('APP_ENV is production', app()->isProduction(), 'Set APP_ENV=production');
        $this->check('APP_DEBUG is off', ! config('app.debug'), 'Set APP_DEBUG=false — debug pages leak code and settings');
        $this->check('APP_KEY is set', filled(config('app.key')), 'Run php artisan key:generate once');
        $this->check('APP_URL uses https', $https(config('app.url')), 'Serve the API over https');
        $this->check('FRONTEND_URL uses https', $https(config('saas.frontend_url')), 'Serve the React app over https');
        $this->check('Session cookie is secure', (bool) config('session.secure'), 'Set SESSION_SECURE_COOKIE=true');
        $this->check('SANCTUM_STATEFUL_DOMAINS is set', filled(config('sanctum.stateful')), 'List your frontend domain');
        $this->check('Mail actually sends', ! in_array(config('mail.default'), ['log', 'array'], true), 'Set MAIL_MAILER=smtp (or another real mailer)');
        $this->check('Queue is asynchronous', config('queue.default') !== 'sync', 'Use QUEUE_CONNECTION=redis or database and run queue:work');
        $this->check('Super admin 2FA required', (bool) config('saas.admin_require_2fa'), 'Leave ADMIN_REQUIRE_2FA empty or set it to true', 'warn');
        $this->check('Admin idle timeout on', (int) config('saas.admin_idle_minutes') > 0, 'Set ADMIN_IDLE_TIMEOUT_MINUTES (e.g. 30)', 'warn');
        $channel = (string) config('logging.default');
        if ($channel === 'stack') {
            $channel = (string) (((array) config('logging.channels.stack.channels'))[0] ?? 'single');
        }
        $this->check('Log level is not debug', config("logging.channels.{$channel}.level", 'debug') !== 'debug', 'Set LOG_LEVEL=warning (or error)', 'warn');

        // Integrations (secret की value कभी नहीं दिखाते)
        $this->check('Meta app secret set (WhatsApp / Facebook webhooks)', filled(config('services.meta.app_secret')), 'Set META_APP_SECRET', 'warn');
        $this->check('Meta webhook verify token set', filled(config('services.meta.webhook_verify_token')), 'Set META_WEBHOOK_VERIFY_TOKEN', 'warn');
        $mode = $gateway->mode();
        $this->check("WebsikhPay mode is live (now: {$mode})", $mode === 'live', 'Set WEBSIKHPAY_MODE=live after testing', 'warn');
        $problem = $gateway->configError($mode);
        $this->check('WebsikhPay configured for that mode', $problem === null, (string) $problem, 'warn');

        // Services
        $this->check('Database reachable', $this->tries(fn () => DB::select('select 1')), 'Check DB_* settings');
        $this->check('Cache reachable', $this->tries(function () {
            $token = bin2hex(random_bytes(4));
            Cache::put('production-check', $token, 10);

            return Cache::get('production-check') === $token;
        }), 'Check CACHE_STORE / REDIS_*');
        $this->check('Queue reachable', $this->tries(fn () => Queue::size() >= 0), 'Check QUEUE_CONNECTION / REDIS_*');
        $beat = Cache::get(SystemMonitorController::HEARTBEAT_KEY);
        $this->check('Scheduler ran in the last 5 minutes', $beat && now()->diffInMinutes($beat) <= 5,
            'Add the cron entry: * * * * * php artisan schedule:run', 'warn');
        $this->check('storage/ writable', is_writable(storage_path('app')) && is_writable(storage_path('logs')), 'Fix storage permissions');
        $this->check('Public storage linked', is_link(public_path('storage')) || is_dir(public_path('storage')), 'Run php artisan storage:link', 'warn');

        $this->table(['Result', 'Check', 'Fix'], $this->rows);
        $fails = count(array_filter($this->rows, fn ($r) => str_contains($r[0], 'FAIL')));
        $warns = count(array_filter($this->rows, fn ($r) => str_contains($r[0], 'WARN')));
        $fails > 0
            ? $this->error("{$fails} problem(s) must be fixed before going live. {$warns} warning(s).")
            : $this->info("No blocking problems. {$warns} warning(s).");

        return $fails > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function check(string $label, bool $ok, string $fix, string $severity = 'fail'): void
    {
        $this->rows[] = [$ok ? '<info>OK</info>' : ($severity === 'fail' ? '<error>FAIL</error>' : '<comment>WARN</comment>'), $label, $ok ? '' : $fix];
    }

    private function tries(callable $fn): bool
    {
        try {
            return (bool) $fn();
        } catch (\Throwable) {
            return false;
        }
    }
}
