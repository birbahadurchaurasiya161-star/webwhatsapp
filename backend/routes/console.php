<?php

use App\Http\Controllers\Api\V1\Admin\SystemMonitorController;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Lead follow-up reminders — हर मिनट (Laragon / server पर `php artisan schedule:work` या cron चलाएँ)
Schedule::command('leads:send-reminders')->everyMinute()->withoutOverlapping();
Schedule::command('tasks:send-reminders')->everyMinute()->withoutOverlapping();

// WhatsApp follow-up automations (unanswered / no customer reply) — docs/WHATSAPP_AUTOMATION.md
Schedule::command('automations:follow-ups')->everyFiveMinutes()->withoutOverlapping();
// Flow builder के Wait steps — समय पूरा होने पर flow आगे
Schedule::command('automations:resume-waits')->everyMinute()->withoutOverlapping();

// WhatsApp campaigns — scheduled शुरू करना + sending queue (rate_per_minute) — docs/WHATSAPP_CAMPAIGNS.md
Schedule::command('campaigns:run')->everyMinute()->withoutOverlapping();

// Facebook Lead Ads: token health (रद्द / expire होने वाले tokens → "Reconnect" + email)
Schedule::command('facebook:check-connections')->dailyAt('03:30')->withoutOverlapping();

// Instagram: 60-दिन token expire से पहले refresh + रद्द accounts → "Reconnect" + email
Schedule::command('instagram:check-accounts')->dailyAt('04:00')->withoutOverlapping();

// YouTube: channel आँकड़े refresh + Google access रद्द → "Reconnect" + email; 30 दिन पुराना data हटाओ
Schedule::command('youtube:check-channels')->dailyAt('05:00')->withoutOverlapping();

// WhatsApp: token / permissions / account review / number quality — रोज़; खराब token → "Needs reconnect" + email; 30 दिन पुराने API logs हटाओ
Schedule::command('whatsapp:check-accounts')->dailyAt('02:30')->withoutOverlapping();

// Subscriptions: trial ख़त्म → Free, period ख़त्म → renewal request / scheduled downgrade, grace ख़त्म → Free — docs/BILLING.md
Schedule::command('billing:process')->hourly()->withoutOverlapping();

// Super Admin → System: scheduler चल रहा है या नहीं (हर मिनट heartbeat)
Schedule::call(fn () => Cache::forever(SystemMonitorController::HEARTBEAT_KEY, now()->toIso8601String()))
    ->everyMinute()->name('monitor-heartbeat')->withoutOverlapping();

// WhatsApp webhooks: failed / अटके events दोबारा queue में + 30 दिन पुराने processed events हटाओ
Schedule::command('whatsapp:retry-webhooks')->everyFifteenMinutes()->withoutOverlapping();
