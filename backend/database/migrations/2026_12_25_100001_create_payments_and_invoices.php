<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Payment gateway (Step 35) — docs/BILLING.md "Payments, invoices and refunds"
 *
 * नई tables (मौजूदा कुछ नहीं बदला):
 *  - subscription_payments 🏢 → एक order पर कई कोशिशें (gateway link expire / fail / दोबारा pay) — हर कोशिश का
 *    status, UTR, कारण; refund tracking भी यहीं (gateway में refund API नहीं, refund बाहर होता है और यहाँ दर्ज)।
 *    Card / UPI credentials कभी नहीं — सिर्फ़ gateway का order id और bank का UTR (reference)।
 *  - invoices 🏢              → हर confirmed payment का invoice; number बिना gap के (series + year + sequence),
 *    seller / buyer details उस समय की snapshot (बाद में settings बदलें तो पुराना invoice नहीं बदलता)।
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscription_payments', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('subscription_order_id')->constrained()->cascadeOnDelete();
            $table->string('gateway', 20);                                   // websikhpay | manual
            $table->string('mode', 10)->nullable();                          // test | live (gateway); manual = NULL
            $table->string('gateway_order_id', 100)->nullable()->unique();   // ORD-2026-000001-ab12
            $table->string('method', 30)->nullable();                        // upi | bank_transfer | cash …
            $table->decimal('amount', 12, 2);
            $table->char('currency', 3)->default('INR');
            $table->string('status', 20)->default('created');                // created | pending | success | failed | review
            $table->string('reference', 191)->nullable();                    // UTR / bank reference
            $table->string('failure_reason', 255)->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            // Refund tracking (gateway के बाहर किया गया refund — super admin दर्ज करता है)
            $table->string('refund_status', 20)->default('none');           // none | pending | processed | failed
            $table->decimal('refunded_amount', 12, 2)->default(0);
            $table->string('refund_reference', 191)->nullable();
            $table->string('refund_reason', 255)->nullable();
            $table->timestamp('refund_requested_at')->nullable();
            $table->timestamp('refunded_at')->nullable();
            $table->foreignId('refund_updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['tenant_id', 'status']);
            $table->index(['status', 'created_at']);
        });

        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('subscription_order_id')->constrained()->restrictOnDelete();
            $table->foreignId('subscription_payment_id')->nullable()->constrained()->nullOnDelete();
            $table->string('series', 10);                                    // INV | TEST
            $table->unsignedSmallInteger('year');
            $table->unsignedInteger('sequence');
            $table->string('number', 30)->unique();                          // INV-2026-000001
            $table->string('mode', 10)->default('live');                     // live | test
            $table->timestamp('issued_at');
            $table->json('seller');
            $table->json('buyer');
            $table->json('items');
            $table->decimal('subtotal', 12, 2);
            $table->decimal('credit', 12, 2)->default(0);
            $table->decimal('total', 12, 2);
            $table->char('currency', 3)->default('INR');
            $table->timestamps();

            $table->unique(['series', 'year', 'sequence']);
            $table->index(['tenant_id', 'issued_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoices');
        Schema::dropIfExists('subscription_payments');
    }
};
