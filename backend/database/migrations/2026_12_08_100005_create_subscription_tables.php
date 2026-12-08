<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * subscription_plans 🌐 · subscriptions 🏢
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscription_plans', function (Blueprint $table) {
            $table->id();
            $table->string('name', 50);
            $table->string('slug', 50)->unique();
            $table->string('description')->nullable();
            $table->decimal('price_monthly', 12, 2);
            $table->decimal('price_yearly', 12, 2);
            $table->char('currency', 3)->default('INR');
            $table->unsignedSmallInteger('trial_days')->default(14);
            // NULL = unlimited
            $table->unsignedInteger('max_users')->nullable();
            $table->unsignedInteger('max_contacts')->nullable();
            $table->unsignedInteger('max_whatsapp_numbers')->nullable();
            $table->unsignedInteger('max_campaigns_per_month')->nullable();
            $table->json('features')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('subscription_plan_id')->constrained()->restrictOnDelete();
            $table->string('status', 20);
            $table->string('billing_cycle', 10)->default('monthly');
            $table->decimal('amount', 12, 2);   // ख़रीद के समय की कीमत
            $table->char('currency', 3)->default('INR');
            $table->timestamp('trial_ends_at')->nullable();
            $table->timestamp('current_period_start')->nullable();
            $table->timestamp('current_period_end')->nullable()->index();  // renewal job
            $table->timestamp('canceled_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->string('gateway', 20)->nullable();
            $table->string('gateway_subscription_id', 191)->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscriptions');
        Schema::dropIfExists('subscription_plans');
    }
};
