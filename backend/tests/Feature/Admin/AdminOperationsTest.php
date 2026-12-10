<?php

use App\Enums\SubscriptionStatus;
use App\Enums\WebhookEventStatus;
use App\Enums\WhatsappAccountStatus;
use App\Models\AuditLog;
use App\Models\Role;
use App\Models\Subscription;
use App\Models\SubscriptionOrder;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;
use App\Models\TenantUser;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Models\WhatsappAccount;
use App\Models\WhatsappApiLog;
use App\Models\WhatsappNumber;
use App\Support\Monitoring\SecretMasker;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\SubscriptionPlanSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| Super Admin (Step 36) — subscriptions, payment reports, WhatsApp status,
| system monitoring, और admin / business access का पूरा अलगाव
|--------------------------------------------------------------------------
*/

function opsAdmin(string $email = 'ops@platform.test'): User
{
    $admin = User::factory()->create(['email' => $email, 'password' => 'Admin@12345']);
    $admin->forceFill(['is_super_admin' => true])->save();

    return $admin->fresh();
}

/** Paid payment row (manual या gateway) — report के लिए */
function paymentRow(int $tenantId, array $attrs): SubscriptionPayment
{
    $plan = SubscriptionPlan::where('slug', 'basic')->firstOrFail();
    $order = SubscriptionOrder::withoutTenantScope()->create([
        'tenant_id' => $tenantId, 'number' => 'ORD-2026-'.str_pad((string) random_int(1, 999999), 6, '0', STR_PAD_LEFT),
        'subscription_plan_id' => $plan->id, 'billing_cycle' => 'monthly', 'kind' => 'new', 'status' => 'paid',
        'plan_price' => 999, 'credit' => 0, 'amount' => 999, 'currency' => 'INR',
    ]);

    $payment = (new SubscriptionPayment)->forceFill([
        'tenant_id' => $tenantId, 'subscription_order_id' => $order->id, 'gateway' => 'manual', 'method' => 'upi',
        'amount' => 999, 'currency' => 'INR', 'status' => 'success', 'paid_at' => now(), ...$attrs,
    ]);
    $payment->save();

    return $payment;
}

beforeEach(function () {
    $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);
    $this->seed([PermissionSeeder::class, RoleSeeder::class, SubscriptionPlanSeeder::class]);
    $this->admin = opsAdmin();
    [$this->owner, $this->shop] = createTenantMember('owner@shop.test', 'Shop');
    [, $this->other] = createTenantMember('owner@other.test', 'Other');
});

it('blocks business users from every new admin endpoint', function (string $method, string $uri) {
    $this->json($method, $uri)->assertUnauthorized();
    $this->actingAs($this->owner, 'web')->json($method, $uri)->assertForbidden();
})->with([
    ['GET', '/api/v1/admin/subscriptions'],
    ['GET', '/api/v1/admin/reports/payments'],
    ['GET', '/api/v1/admin/reports/payments/export'],
    ['GET', '/api/v1/admin/whatsapp'],
    ['GET', '/api/v1/admin/system'],
    ['GET', '/api/v1/admin/system/logs'],
    ['GET', '/api/v1/admin/system/failed-jobs'],
    ['POST', '/api/v1/admin/system/failed-jobs/x/retry'],
    ['DELETE', '/api/v1/admin/system/failed-jobs/x'],
]);

it('keeps super admins out of the business app entirely', function () {
    // Admin को किसी workspace में member बना भी दें — फिर भी business data नहीं
    TenantUser::query()->create(['tenant_id' => $this->shop->id, 'user_id' => $this->admin->id,
        'role_id' => Role::query()->where('slug', 'owner')->value('id'), 'status' => 'active']);

    $this->postJson('/api/v1/auth/login', ['email' => 'ops@platform.test', 'password' => 'Admin@12345'])
        ->assertForbidden()->assertJsonPath('message', 'Platform administrators must sign in at the admin panel.');
    $this->assertGuest('web');

    $this->actingAs($this->admin, 'web')->getJson('/api/v1/contacts')->assertForbidden();
});

it('never remembers admin logins', function () {
    $res = $this->postJson('/api/v1/admin/auth/login', ['email' => 'ops@platform.test', 'password' => 'Admin@12345', 'remember' => true])->assertOk();

    expect(collect($res->headers->getCookies())->contains(fn ($c) => str_starts_with($c->getName(), 'remember_web_')))->toBeFalse();
});

it('ends an idle admin session', function () {
    config(['saas.admin_idle_minutes' => 30]);
    $this->postJson('/api/v1/admin/auth/login', ['email' => 'ops@platform.test', 'password' => 'Admin@12345'])->assertOk();
    $this->getJson('/api/v1/admin/me')->assertOk();

    $this->travel(20)->minutes();
    $this->getJson('/api/v1/admin/me')->assertOk(); // activity → timer reset

    $this->travel(31)->minutes();
    $this->getJson('/api/v1/admin/me')->assertUnauthorized()->assertJsonPath('reason', 'idle_timeout');
    $this->assertGuest('web');
});

it('restricts the admin panel to allowed IPs when configured', function () {
    config(['saas.admin_allowed_ips' => ['10.0.0.0/8']]);

    $this->postJson('/api/v1/admin/auth/login', ['email' => 'ops@platform.test', 'password' => 'Admin@12345'])->assertForbidden();
    $this->actingAs($this->admin, 'web')->getJson('/api/v1/admin/me')->assertForbidden();
    expect(AuditLog::where('event', 'admin.login_blocked_ip')->exists())->toBeTrue();

    $this->withServerVariables(['REMOTE_ADDR' => '10.1.2.3'])->getJson('/api/v1/admin/me')->assertOk();
});

it('lists current subscriptions with filters and expiry', function () {
    subscribeTenant($this->shop, 'basic', ['status' => SubscriptionStatus::Active, 'current_period_end' => now()->addDays(5)]);
    subscribeTenant($this->other, 'pro', ['status' => SubscriptionStatus::Trialing, 'trial_ends_at' => now()->addDays(20)]);

    $this->actingAs($this->admin, 'web');
    $all = $this->getJson('/api/v1/admin/subscriptions')->assertOk();
    // हर business की सिर्फ़ अभी वाली (सबसे नई) subscription
    expect($all->json('meta.total'))->toBe(2)
        ->and($all->json('summary.by_status.active'))->toBe(1)
        ->and($all->json('summary.expiring_7d'))->toBe(1);

    expect($this->getJson('/api/v1/admin/subscriptions?status=trialing')->json('data.0.tenant.name'))->toBe('Other');
    expect($this->getJson('/api/v1/admin/subscriptions?expiring=7')->json('data'))->toHaveCount(1)
        ->and($this->getJson('/api/v1/admin/subscriptions?plan=pro')->json('data.0.plan.slug'))->toBe('pro');
});

it('reports only real money: manual and live payments, minus processed refunds', function () {
    paymentRow($this->shop->id, ['amount' => 999]);
    paymentRow($this->other->id, ['gateway' => 'websikhpay', 'mode' => 'live', 'amount' => 4999, 'reference' => 'UTR1',
        'refund_status' => 'processed', 'refunded_amount' => 500, 'refunded_at' => now()]);
    paymentRow($this->shop->id, ['gateway' => 'websikhpay', 'mode' => 'test', 'amount' => 7999]); // test — कभी नहीं गिना
    paymentRow($this->shop->id, ['status' => 'failed', 'paid_at' => null]);
    paymentRow($this->shop->id, ['status' => 'review', 'amount' => 100]);

    $this->actingAs($this->admin, 'web');
    $r = $this->getJson('/api/v1/admin/reports/payments')->assertOk()->json('data');

    expect($r['totals'])->toMatchArray(['collected' => 5998, 'refunded' => 500, 'net' => 5498, 'payments' => 2, 'failed' => 1, 'test_payments_excluded' => 1])
        ->and($r['totals']['review'])->toBe(['count' => 1, 'amount' => 100])
        ->and($r['by_month'])->toHaveCount(12)
        ->and(end($r['by_month'])['collected'])->toBe(5998)
        ->and(collect($r['by_method'])->pluck('label')->all())->toBe(['UPI (WebsikhPay)', 'UPI (manual)'])
        ->and($r['top_businesses'][0]['name'])->toBe('Other');

    // Range के बाहर → 0
    expect($this->getJson('/api/v1/admin/reports/payments?from=2020-01-01&to=2020-01-31')->json('data.totals.collected'))->toBe(0);
    $this->getJson('/api/v1/admin/reports/payments?from=2026-05-01&to=2026-01-01')->assertUnprocessable();
});

it('exports payments as CSV without test payments and with formula protection', function () {
    paymentRow($this->shop->id, ['reference' => '=HYPERLINK("x")']);
    paymentRow($this->shop->id, ['gateway' => 'websikhpay', 'mode' => 'test', 'reference' => 'TEST-UTR']);

    $this->actingAs($this->admin, 'web');
    $csv = $this->get('/api/v1/admin/reports/payments/export')->assertOk()->streamedContent();

    expect($csv)->toContain("'=HYPERLINK")->not->toContain('TEST-UTR')
        ->and(AuditLog::where('event', 'admin.reports.payments_exported')->exists())->toBeTrue();
});

it('shows WhatsApp connection health across businesses without tokens', function () {
    $ok = WhatsappAccount::factory()->create(['tenant_id' => $this->shop->id, 'status' => WhatsappAccountStatus::Active,
        'webhook_subscribed_at' => now(), 'access_token' => 'EAAsecretsecretsecretsecret123']);
    $bad = WhatsappAccount::factory()->create(['tenant_id' => $this->other->id, 'status' => WhatsappAccountStatus::Error,
        'last_error' => 'Token invalid access_token=EAAleakedleakedleakedleaked', 'access_token' => 'EAAothersecretothersecret999']);
    WhatsappNumber::factory()->create(['tenant_id' => $this->shop->id, 'whatsapp_account_id' => $ok->id, 'quality_rating' => 'green']);
    WhatsappApiLog::withoutTenantScope()->create(['tenant_id' => $this->other->id, 'whatsapp_account_id' => $bad->id,
        'operation' => 'send', 'method' => 'POST', 'endpoint' => '/messages', 'http_status' => 401, 'success' => false, 'created_at' => now()]);

    $this->actingAs($this->admin, 'web');
    $res = $this->getJson('/api/v1/admin/whatsapp')->assertOk();

    expect($res->json('meta.total'))->toBe(2)
        ->and($res->json('summary.accounts_by_status.error'))->toBe(1)
        ->and($res->json('summary.numbers_by_quality.green'))->toBe(1)
        ->and($res->json('summary.api_errors_24h'))->toBe(1)
        ->and($res->getContent())->not->toContain('EAAsecret')->not->toContain('EAAothersecret')->not->toContain('EAAleaked');

    $attention = $this->getJson('/api/v1/admin/whatsapp?status=attention')->json('data');
    expect(collect($attention)->pluck('tenant.name')->all())->toBe(['Other'])
        ->and($attention[0]['api_errors_24h'])->toBe(1);
});

it('reports system health, errors and masked logs', function () {
    $log = storage_path('logs/laravel.log');
    $backup = file_exists($log) ? file_get_contents($log) : null;
    file_put_contents($log, implode("\n", [
        '['.now()->subMinutes(5)->format('Y-m-d H:i:s').'] testing.ERROR: Graph call failed access_token=EAAtopsecrettopsecrettopsecret {"exception":"x"}',
        '#0 /app/Services/Foo.php(12): bar()',
        '['.now()->subMinutes(4)->format('Y-m-d H:i:s').'] testing.INFO: Campaign started',
        '['.now()->subMinutes(3)->format('Y-m-d H:i:s').'] testing.WARNING: Slow query password=hunter2',
    ])."\n");

    try {
        WebhookEvent::query()->create(['tenant_id' => $this->shop->id, 'source' => 'meta', 'event_type' => 'messages',
            'payload' => [], 'signature_valid' => true, 'status' => WebhookEventStatus::Failed, 'attempts' => 3, 'error' => 'boom', 'received_at' => now()]);
        DB::table('failed_jobs')->insert(['uuid' => $uuid = (string) Str::uuid(), 'connection' => 'redis', 'queue' => 'default',
            'payload' => json_encode(['displayName' => 'App\\Jobs\\SendWhatsAppMessage', 'attempts' => 3]),
            'exception' => "RuntimeException: Bearer abc.def.ghi failed\n#0 trace", 'failed_at' => now()]);

        $this->actingAs($this->admin, 'web');
        $o = $this->getJson('/api/v1/admin/system')->assertOk()->json('data');
        expect($o['errors'])->toMatchArray(['log_errors_24h' => 1, 'failed_jobs_total' => 1, 'webhooks_failed_24h' => 1])
            ->and(collect($o['checks'])->firstWhere('key', 'database')['status'])->toBe('ok')
            ->and(collect($o['checks'])->firstWhere('key', 'failed_jobs')['status'])->toBe('warning');

        $logs = $this->getJson('/api/v1/admin/system/logs')->assertOk(); // default: warning और ऊपर
        expect($logs->json('data'))->toHaveCount(2)
            ->and($logs->json('data.0.level'))->toBe('warning')
            ->and($logs->getContent())->not->toContain('EAAtopsecret')->not->toContain('hunter2');
        expect($this->getJson('/api/v1/admin/system/logs?level=error')->json('data'))->toHaveCount(1);

        $jobs = $this->getJson('/api/v1/admin/system/failed-jobs')->assertOk();
        expect($jobs->json('data.0.job'))->toBe('SendWhatsAppMessage')
            ->and($jobs->json('data.0.exception'))->not->toContain('abc.def.ghi');

        $this->deleteJson("/api/v1/admin/system/failed-jobs/{$uuid}")->assertOk();
        expect(DB::table('failed_jobs')->count())->toBe(0)
            ->and(AuditLog::where('event', 'admin.system.job_deleted')->exists())->toBeTrue();
        $this->deleteJson("/api/v1/admin/system/failed-jobs/{$uuid}")->assertNotFound();
    } finally {
        $backup === null ? @unlink($log) : file_put_contents($log, $backup);
    }
});

it('masks common secrets', function () {
    expect(SecretMasker::mask('token=abc123&x=1 "password": "p@ss" Authorization: Bearer xyz sk_live_ABCDEFGHIJKL EAA'.str_repeat('a', 30)))
        ->not->toContain('abc123')->not->toContain('p@ss')->not->toContain('xyz')->not->toContain('sk_live_ABC')->not->toContain('EAAaaa');
});
