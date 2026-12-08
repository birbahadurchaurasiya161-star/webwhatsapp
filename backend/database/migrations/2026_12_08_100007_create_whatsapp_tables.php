<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * whatsapp_accounts 🏢 (WABA) · whatsapp_numbers 🏢
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('waba_id', 64)->unique();          // global unique: एक WABA एक ही tenant से
            $table->string('meta_business_id', 64)->nullable();
            $table->string('name', 150)->nullable();
            $table->char('currency', 3)->nullable();
            $table->text('access_token');                     // 🔒 encrypted (model cast)
            $table->timestamp('token_expires_at')->nullable();
            $table->string('status', 20)->default('pending');
            $table->timestamp('webhook_subscribed_at')->nullable();
            $table->foreignId('connected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('whatsapp_numbers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('whatsapp_account_id')->constrained()->cascadeOnDelete();
            $table->string('phone_number_id', 64)->unique();  // ⭐ webhook → tenant पहचान
            $table->string('display_phone_number', 20);
            $table->string('verified_name', 150)->nullable();
            $table->string('quality_rating', 10)->default('unknown');
            $table->string('messaging_limit_tier', 20)->nullable();
            $table->string('status', 20)->default('pending');
            $table->boolean('is_default')->default(false);
            $table->timestamps();
            $table->softDeletes();

            $table->index(['tenant_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_numbers');
        Schema::dropIfExists('whatsapp_accounts');
    }
};
