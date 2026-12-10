<?php

use App\Enums\BillingCycle;
use App\Enums\OrderStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Invoice;
use App\Models\Role;
use App\Models\Subscription;
use App\Models\SubscriptionOrder;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\Billing\SubscriptionService;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\SubscriptionPlanSeeder;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;

/*
|--------------------------------------------------------------------------
| Payment gateway (WebsikhPay UPI) — docs/BILLING.md "Online payment", "Invoices", "Refunds"
| Plan सिर्फ़ तब active जब gateway की status API SUCCESS + पूरा amount कहे।
|--------------------------------------------------------------------------
*/

function gwPlan(string $slug): SubscriptionPlan
{
    return SubscriptionPlan::query()->where('slug', $slug)->firstOrFail();
}

/** Gateway का status (fake check-order-status इसे लौटाता है) */
function fakeGateway(string $status = 'PENDING', ?int $amount = null, ?string $utr = null): void
{
    app()->instance('test.gateway.status', array_filter(['status' => $status, 'amount' => $amount, 'utr' => $utr], fn ($v) => $v !== null));
}

function registerGatewayFake(): void
{
    Http::fake([
        '*/api/create-order' => Http::response([
            'status' => true, 'message' => 'Order Created Successfully',
            'result' => ['orderId' => 'x', 'payment_url' => 'http://gw.test/payment/instant-pay/tok123'],
        ], 201),
        '*/api/check-order-status' => fn () => Http::response([
            'status' => 'COMPLETED', 'message' => 'x', 'result' => app('test.gateway.status'),
        ]),
    ]);
}

function platformAdmin(): User
{
    $admin = User::factory()->create(['email' => 'pay-root@platform.test']);
    $admin->forceFill(['is_super_admin' => true])->save();

    return $admin->fresh();
}

beforeEach(function () {
    config([
        'services.websikhpay.mode' => 'test',
        'services.websikhpay.test' => ['base_url' => 'http://gw.test', 'user_token' => 'test-merchant-token'],
        'services.websikhpay.live' => ['base_url' => 'https://live.gw.test', 'user_token' => 'live-merchant-token'],
        'saas.frontend_url' => 'http://localhost:5173',
    ]);
    $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);
    fakeGateway();
    registerGatewayFake();
    $this->seed([PermissionSeeder::class, RoleSeeder::class, SubscriptionPlanSeeder::class]);
    [$this->owner, $this->shop] = createTenantMember('owner@shop.test', 'Shop');
    [$this->agent] = createTenantMember('agent@shop.test', 'Shop', Role::AGENT, $this->shop);
    [$this->otherOwner, $this->other] = createTenantMember('owner@other.test', 'Other');

    subscribeTenant($this->shop, 'free');
    $this->actingAs($this->owner, 'web')
        ->postJson('/api/v1/billing/change', ['plan_id' => gwPlan('basic')->id, 'billing_cycle' => 'monthly'])
        ->assertOk()->assertJsonPath('data.action', 'order');
    $this->order = SubscriptionOrder::withoutTenantScope()->where('tenant_id', $this->shop->id)->sole();
});

it('shows online payment only when the current mode is configured, and never test mode in production', function () {
    expect($this->getJson('/api/v1/billing')->json('data.online_payment'))->toMatchArray(['enabled' => true, 'mode' => 'test']);

    config(['services.websikhpay.test.user_token' => null]);
    expect($this->getJson('/api/v1/billing')->json('data.online_payment.enabled'))->toBeFalse();
    $this->postJson("/api/v1/billing/orders/{$this->order->ulid}/pay", ['mobile' => '9876543210'])->assertUnprocessable();

    config(['services.websikhpay.test.user_token' => 'test-merchant-token']);
    app()->detectEnvironment(fn () => 'production');
    expect($this->getJson('/api/v1/billing')->json('data.online_payment.enabled'))->toBeFalse();

    // Live: सिर्फ़ https
    config(['services.websikhpay.mode' => 'live', 'services.websikhpay.live.base_url' => 'http://insecure.test']);
    expect($this->getJson('/api/v1/billing')->json('data.online_payment.enabled'))->toBeFalse();
    app()->detectEnvironment(fn () => 'testing');
});

it('starts a gateway payment with the mode token, order amount and a fresh gateway order id', function () {
    $res = $this->postJson("/api/v1/billing/orders/{$this->order->ulid}/pay", ['mobile' => '9876543210'])->assertOk();
    expect($res->json('data.payment_url'))->toBe('http://gw.test/payment/instant-pay/tok123')
        ->and($res->json('data.mode'))->toBe('test');

    $payment = SubscriptionPayment::withoutTenantScope()->sole();
    expect($payment->status)->toBe('pending')->and($payment->mode)->toBe('test')
        ->and($payment->gateway_order_id)->toMatch('/^'.preg_quote($this->order->number, '/').'-[a-z0-9]{4}$/');

    Http::assertSent(fn (HttpRequest $r) => $r->url() === 'http://gw.test/api/create-order'
        && $r['user_token'] === 'test-merchant-token'
        && (int) $r['amount'] === 999
        && $r['order_id'] === $payment->gateway_order_id
        && $r['customer_mobile'] === '9876543210'
        && $r['redirect_url'] === "http://localhost:5173/billing?payment={$this->order->ulid}");

    // Mobile कहीं store नहीं
    expect(json_encode($payment->getAttributes()))->not->toContain('9876543210');
});

it('validates the mobile number and permissions for paying', function () {
    $this->postJson("/api/v1/billing/orders/{$this->order->ulid}/pay", ['mobile' => '12345'])->assertUnprocessable()->assertJsonValidationErrors('mobile');

    freshBrowser();
    $this->actingAs($this->agent, 'web')->postJson("/api/v1/billing/orders/{$this->order->ulid}/pay", ['mobile' => '9876543210'])->assertForbidden();

    freshBrowser();
    $this->actingAs($this->otherOwner, 'web')->postJson("/api/v1/billing/orders/{$this->order->ulid}/pay", ['mobile' => '9876543210'])->assertNotFound();
    Http::assertNothingSent();
});

it('activates the plan and issues an invoice only when the gateway confirms the full amount', function () {
    $this->postJson("/api/v1/billing/orders/{$this->order->ulid}/pay", ['mobile' => '9876543210'])->assertOk();

    fakeGateway('PENDING');
    $this->postJson("/api/v1/billing/orders/{$this->order->ulid}/verify")->assertOk()->assertJsonPath('data.result', 'pending');
    expect($this->order->fresh()->status)->toBe(OrderStatus::Pending)->and(Invoice::withoutTenantScope()->count())->toBe(0);

    fakeGateway('SUCCESS', 999, 'UTR123456789');
    $this->postJson("/api/v1/billing/orders/{$this->order->ulid}/verify")->assertOk()->assertJsonPath('data.result', 'paid');

    $order = $this->order->fresh();
    $current = Subscription::withoutTenantScope()->where('tenant_id', $this->shop->id)->latest('id')->first();
    $payment = SubscriptionPayment::withoutTenantScope()->sole();
    $invoice = Invoice::withoutTenantScope()->sole();
    expect($order->status)->toBe(OrderStatus::Paid)
        ->and($order->payment_reference)->toBe('UTR123456789')
        ->and($current->plan->slug)->toBe('basic')->and($current->status)->toBe(SubscriptionStatus::Active)
        ->and($payment->status)->toBe('success')->and($payment->reference)->toBe('UTR123456789')
        ->and($invoice->mode)->toBe('test')
        ->and($invoice->number)->toStartWith('TEST/')
        ->and((float) $invoice->total)->toBe(999.0)
        ->and($invoice->subscription_payment_id)->toBe($payment->id);

    $data = $this->getJson('/api/v1/billing')->json('data');
    expect($data['payments'][0])->toMatchArray(['status' => 'success', 'reference' => 'UTR123456789'])
        ->and($data['invoices'][0]['number'])->toBe($invoice->number);
});

it('records a failed payment and lets the customer try again', function () {
    $this->postJson("/api/v1/billing/orders/{$this->order->ulid}/pay", ['mobile' => '9876543210'])->assertOk();
    fakeGateway('FAILURE');
    $this->postJson("/api/v1/billing/orders/{$this->order->ulid}/verify")->assertOk()->assertJsonPath('data.result', 'failed');

    expect(SubscriptionPayment::withoutTenantScope()->sole()->status)->toBe('failed')
        ->and($this->order->fresh()->status)->toBe(OrderStatus::Pending);

    fakeGateway();
    $this->postJson("/api/v1/billing/orders/{$this->order->ulid}/pay", ['mobile' => '9876543210'])->assertOk();
    expect(SubscriptionPayment::withoutTenantScope()->count())->toBe(2);
});

it('puts an under-payment on review instead of activating', function () {
    $this->postJson("/api/v1/billing/orders/{$this->order->ulid}/pay", ['mobile' => '9876543210'])->assertOk();

    fakeGateway('SUCCESS', 1, 'UTR1');
    $this->postJson("/api/v1/billing/orders/{$this->order->ulid}/verify")->assertOk()->assertJsonPath('data.result', 'needs_review');

    $payment = SubscriptionPayment::withoutTenantScope()->sole();
    expect($this->order->fresh()->status)->toBe(OrderStatus::Pending)
        ->and($payment->status)->toBe('review')
        ->and($payment->failure_reason)->toContain('999 was due');
});

it('verifies webhooks through the gateway status API, never the callback body', function () {
    $this->postJson("/api/v1/billing/orders/{$this->order->ulid}/pay", ['mobile' => '9876543210'])->assertOk();
    $gid = SubscriptionPayment::withoutTenantScope()->sole()->gateway_order_id;

    // Forged callback: body कहता है SUCCESS, gateway कहता है PENDING
    freshBrowser();
    fakeGateway('PENDING');
    $this->post('/api/v1/webhooks/websikhpay', ['order_id' => $gid, 'status' => 'SUCCESS', 'amount' => 999])->assertOk();
    expect($this->order->fresh()->status)->toBe(OrderStatus::Pending);

    // Unknown / गलत format वाला order id → gateway से पूछा भी नहीं
    $sent = count(Http::recorded());
    $this->post('/api/v1/webhooks/websikhpay', ['order_id' => "x' OR 1=1", 'status' => 'SUCCESS'])->assertOk();
    $this->post('/api/v1/webhooks/websikhpay', ['order_id' => 'ORD-2026-999999-abcd', 'status' => 'SUCCESS'])->assertOk();
    expect(count(Http::recorded()))->toBe($sent);

    // असली payment — status उसी (test) mode के token से पूछा गया
    fakeGateway('SUCCESS', 999, 'UTR777');
    $this->post('/api/v1/webhooks/websikhpay', ['order_id' => $gid, 'status' => 'SUCCESS'])->assertOk();
    expect($this->order->fresh()->status)->toBe(OrderStatus::Paid);
    Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/api/check-order-status') && $r['user_token'] === 'test-merchant-token');

    // दोबारा callback → कोई double activation / दूसरा invoice नहीं
    $this->post('/api/v1/webhooks/websikhpay', ['order_id' => $gid, 'status' => 'SUCCESS'])->assertOk();
    expect(Subscription::withoutTenantScope()->where('subscription_order_id', $this->order->id)->count())->toBe(1)
        ->and(Invoice::withoutTenantScope()->count())->toBe(1);
});

it('checks a payment with the mode it was created in, even after switching to live', function () {
    $this->postJson("/api/v1/billing/orders/{$this->order->ulid}/pay", ['mobile' => '9876543210'])->assertOk();
    config(['services.websikhpay.mode' => 'live']);

    fakeGateway('SUCCESS', 999, 'UTR42');
    $this->postJson("/api/v1/billing/orders/{$this->order->ulid}/verify")->assertJsonPath('data.result', 'paid');
    Http::assertSent(fn (HttpRequest $r) => $r->url() === 'http://gw.test/api/check-order-status');
    Http::assertNotSent(fn (HttpRequest $r) => str_starts_with($r->url(), 'https://live.gw.test'));
});

it('confirms missed callbacks from the hourly billing job', function () {
    $this->postJson("/api/v1/billing/orders/{$this->order->ulid}/pay", ['mobile' => '9876543210'])->assertOk();

    fakeGateway('SUCCESS', 999, 'UTR999');
    $this->artisan('billing:process')->assertSuccessful();

    expect($this->order->fresh()->status)->toBe(OrderStatus::Paid);
});

it('puts a payment that arrives after the request was canceled on review', function () {
    $this->postJson("/api/v1/billing/orders/{$this->order->ulid}/pay", ['mobile' => '9876543210'])->assertOk();
    $gid = SubscriptionPayment::withoutTenantScope()->sole()->gateway_order_id;
    $this->postJson("/api/v1/billing/orders/{$this->order->ulid}/cancel")->assertOk();

    freshBrowser();
    fakeGateway('SUCCESS', 999, 'UTR555');
    $this->post('/api/v1/webhooks/websikhpay', ['order_id' => $gid])->assertOk();

    $payment = SubscriptionPayment::withoutTenantScope()->sole();
    expect($this->order->fresh()->status)->toBe(OrderStatus::Canceled)
        ->and($payment->status)->toBe('review')->and($payment->reference)->toBe('UTR555');
});

it('creates a payment record and a live invoice for manual confirmations, numbered without gaps', function () {
    $admin = platformAdmin();
    freshBrowser();
    $this->actingAs($admin, 'web')->postJson("/api/v1/admin/billing/orders/{$this->order->ulid}/mark-paid", ['payment_method' => 'bank_transfer', 'payment_reference' => 'NEFT-1'])->assertOk();

    // दूसरे workspace का भी
    subscribeTenant($this->other, 'free');
    $order2 = app(SubscriptionService::class)->change($this->other, gwPlan('pro'), BillingCycle::Yearly, $this->otherOwner)['order'];
    $this->postJson("/api/v1/admin/billing/orders/{$order2->ulid}/mark-paid", ['payment_method' => 'upi', 'payment_reference' => 'UPI-2'])->assertOk();

    $invoices = Invoice::withoutTenantScope()->with('payment')->orderBy('id')->get();
    $fy = now()->month >= 4 ? now()->year : now()->year - 1;
    expect($invoices->pluck('number')->all())->toBe([
        sprintf('INV/%d-%02d/000001', $fy, ($fy + 1) % 100),
        sprintf('INV/%d-%02d/000002', $fy, ($fy + 1) % 100),
    ])->and($invoices[0]->payment->gateway)->toBe('manual')
        ->and($invoices[1]->buyer['name'])->toBe('Other');
});

it('serves invoice PDFs only to the owning workspace', function () {
    freshBrowser();
    $this->actingAs(platformAdmin(), 'web')->postJson("/api/v1/admin/billing/orders/{$this->order->ulid}/mark-paid", ['payment_method' => 'upi', 'payment_reference' => 'UPI-9'])->assertOk();
    $invoice = Invoice::withoutTenantScope()->sole();

    $this->get("/api/v1/admin/billing/invoices/{$invoice->ulid}/pdf")->assertOk()->assertHeader('content-type', 'application/pdf');

    freshBrowser();
    $this->actingAs($this->owner, 'web')->get("/api/v1/billing/invoices/{$invoice->ulid}/pdf")->assertOk()->assertHeader('content-type', 'application/pdf');
    freshBrowser();
    $this->actingAs($this->otherOwner, 'web')->get("/api/v1/billing/invoices/{$invoice->ulid}/pdf")->assertNotFound();
    freshBrowser();
    $this->actingAs($this->owner, 'web')->get("/api/v1/admin/billing/invoices/{$invoice->ulid}/pdf")->assertForbidden();
});

it('tracks refunds recorded by a super admin', function () {
    $admin = platformAdmin();
    freshBrowser();
    $this->actingAs($admin, 'web')->postJson("/api/v1/admin/billing/orders/{$this->order->ulid}/mark-paid", ['payment_method' => 'upi', 'payment_reference' => 'UPI-7'])->assertOk();
    $payment = SubscriptionPayment::withoutTenantScope()->sole();

    $this->postJson("/api/v1/admin/billing/payments/{$payment->ulid}/refund", ['status' => 'processed', 'amount' => 999, 'reason' => 'Duplicate'])
        ->assertUnprocessable()->assertJsonValidationErrors('reference');
    $this->postJson("/api/v1/admin/billing/payments/{$payment->ulid}/refund", ['status' => 'pending', 'amount' => 5000, 'reason' => 'Duplicate'])
        ->assertUnprocessable()->assertJsonValidationErrors('amount');

    $this->postJson("/api/v1/admin/billing/payments/{$payment->ulid}/refund", ['status' => 'pending', 'amount' => 999, 'reason' => 'Customer asked'])
        ->assertOk()->assertJsonPath('data.refund.status', 'pending');
    $this->postJson("/api/v1/admin/billing/payments/{$payment->ulid}/refund", ['status' => 'processed', 'amount' => 999, 'reference' => 'RFND-001', 'reason' => 'Customer asked'])
        ->assertOk()->assertJsonPath('data.refund.status', 'processed');
    $this->postJson("/api/v1/admin/billing/payments/{$payment->ulid}/refund", ['status' => 'pending', 'amount' => 1, 'reason' => 'Again'])
        ->assertUnprocessable();

    // Business को अपने payment पर refund दिखता है
    freshBrowser();
    expect($this->actingAs($this->owner, 'web')->getJson('/api/v1/billing')->json('data.payments.0.refund'))
        ->toMatchArray(['status' => 'processed', 'amount' => 999, 'reference' => 'RFND-001']);

    // Business user refund दर्ज नहीं कर सकता
    $this->postJson("/api/v1/admin/billing/payments/{$payment->ulid}/refund", ['status' => 'processed', 'amount' => 1, 'reference' => 'X-1', 'reason' => 'x'])->assertForbidden();
});

it('shows gateway status to the super admin without exposing the token', function () {
    freshBrowser();
    $res = $this->actingAs(platformAdmin(), 'web')->getJson('/api/v1/admin/billing/payments')->assertOk();

    expect($res->json('gateway'))->toMatchArray(['mode' => 'test', 'enabled' => true])
        ->and($res->json('gateway.callback_url'))->toEndWith('/api/v1/webhooks/websikhpay')
        ->and($res->getContent())->not->toContain('test-merchant-token')->not->toContain('live-merchant-token');
});
