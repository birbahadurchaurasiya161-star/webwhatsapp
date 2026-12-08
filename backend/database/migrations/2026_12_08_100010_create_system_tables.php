<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * integrations 🏢 · webhook_events 🔀 · audit_logs 🔀
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('integrations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 50);
            $table->string('name', 100);
            $table->string('status', 20)->default('active');
            $table->text('credentials')->nullable();          // 🔒 encrypted (model cast)
            $table->json('settings')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->foreignId('connected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['tenant_id', 'provider']);
        });

        Schema::create('webhook_events', function (Blueprint $table) {
            $table->id();
            // पहले NULL; processing में tenant पहचानकर भरा जाता है
            $table->foreignId('tenant_id')->nullable()->constrained()->nullOnDelete();
            $table->string('source', 20);
            $table->string('event_type', 50)->nullable();
            $table->string('external_id', 191)->nullable();
            $table->foreignId('whatsapp_number_id')->nullable()->constrained()->nullOnDelete();
            $table->json('payload');
            $table->boolean('signature_valid')->default(false);
            $table->string('status', 20)->default('received');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->text('error')->nullable();
            $table->timestamp('received_at')->useCurrent();
            $table->timestamp('processed_at')->nullable();

            $table->unique(['source', 'external_id']);        // एक event दो बार नहीं
            $table->index(['status', 'received_at']);         // retry job
            $table->index(['tenant_id', 'received_at']);
        });

        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            // NULL = platform-level (super admin) action
            $table->foreignId('tenant_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('impersonator_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('event', 100);
            $table->string('auditable_type', 100)->nullable();
            $table->unsignedBigInteger('auditable_id')->nullable();
            $table->json('old_values')->nullable();
            $table->json('new_values')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 512)->nullable();
            $table->timestamp('created_at')->useCurrent();   // append-only: updated_at नहीं

            $table->index(['tenant_id', 'created_at']);
            $table->index(['auditable_type', 'auditable_id']);
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('webhook_events');
        Schema::dropIfExists('integrations');
    }
};
