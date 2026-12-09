<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Subscription management (Step 34) — docs/BILLING.md
 *
 * सिर्फ़ जोड़ना (कुछ हटाया / rename नहीं):
 *  - subscription_plans.max_leads        → plan-wise lead limit (पहले नहीं था)
 *  - subscriptions.scheduled_*           → downgrade period ख़त्म होने पर लागू होता है, तब तक pending change कहीं रखना होगा
 *  - subscription_orders 🏢 (नई)          → paid plan बिना payment record के active नहीं होता; gateway बाद में यहीं लिखेगा
 *  - subscriptions.subscription_order_id → कौन-सी period किस order से paid हुई (audit trail)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscription_plans', function (Blueprint $table) {
            $table->unsignedInteger('max_leads')->nullable()->after('max_contacts');   // NULL = unlimited
        });

        Schema::create('subscription_orders', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('number', 30)->unique();                                     // ORD-2026-000001
            $table->foreignId('subscription_plan_id')->constrained()->restrictOnDelete();
            $table->string('billing_cycle', 10);
            $table->string('kind', 20);                                                 // new | upgrade | renewal | downgrade
            $table->decimal('plan_price', 12, 2);                                       // order के समय की कीमत
            $table->decimal('credit', 12, 2)->default(0);                               // पुरानी paid period के बचे दिन
            $table->decimal('amount', 12, 2);                                           // देय राशि = plan_price − credit
            $table->char('currency', 3)->default('INR');
            $table->string('status', 20)->default('pending');                           // pending | paid | canceled | expired
            $table->timestamp('expires_at')->nullable()->index();
            $table->string('payment_method', 30)->nullable();                           // bank_transfer | upi | cash | cheque | gateway | other
            $table->string('payment_reference', 191)->nullable();
            $table->string('gateway', 20)->nullable();                                  // बाद में: razorpay / stripe
            $table->string('gateway_order_id', 191)->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('cancel_reason', 255)->nullable();
            $table->string('notes', 1000)->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'status']);
            $table->index(['status', 'created_at']);
        });

        Schema::table('subscriptions', function (Blueprint $table) {
            $table->foreignId('scheduled_plan_id')->nullable()->after('ends_at')->constrained('subscription_plans')->nullOnDelete();
            $table->string('scheduled_billing_cycle', 10)->nullable()->after('scheduled_plan_id');
            $table->timestamp('scheduled_at')->nullable()->after('scheduled_billing_cycle');
            $table->foreignId('subscription_order_id')->nullable()->after('scheduled_at')->constrained()->nullOnDelete();
            $table->index(['status', 'trial_ends_at']);
        });
    }

    public function down(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->dropIndex(['status', 'trial_ends_at']);
            $table->dropConstrainedForeignId('subscription_order_id');
            $table->dropConstrainedForeignId('scheduled_plan_id');
            $table->dropColumn(['scheduled_billing_cycle', 'scheduled_at']);
        });
        Schema::dropIfExists('subscription_orders');
        Schema::table('subscription_plans', function (Blueprint $table) {
            $table->dropColumn('max_leads');
        });
    }
};
