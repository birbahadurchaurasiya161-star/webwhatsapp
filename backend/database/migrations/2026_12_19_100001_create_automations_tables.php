<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WhatsApp Automation (Step 28) — पहले simple rule-based ("When X → if Y → do Z")।
 *
 * क्यों नई tables: automation का अपना data है (rules, round-robin state) और हर चलने का log चाहिए;
 * मौजूदा tables में इसकी जगह नहीं।
 *  - automations: एक rule = trigger + conditions (json) + actions (json)। `graph` + `definition_version`
 *    बाद के visual drag-and-drop builder के लिए (docs/WHATSAPP_AUTOMATION.md §Visual builder)।
 *  - automation_runs: हर चलना (सफल / skip / fail + कारण)। unique(automation_id, dedupe_key) =
 *    duplicate trigger protection (webhook retry / दो workers पर भी एक event पर एक ही बार)।
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('automations', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('description', 500)->nullable();
            $table->string('trigger', 30);                 // keyword | welcome | outside_hours | unanswered | no_customer_reply | lead_created
            $table->json('conditions')->nullable();
            $table->json('actions');
            $table->json('graph')->nullable();              // भविष्य: visual builder nodes / edges
            $table->unsignedSmallInteger('definition_version')->default(1);
            $table->json('state')->nullable();              // round-robin cursor आदि
            $table->boolean('is_active')->default(false);
            $table->timestamp('activated_at')->nullable(); // इससे पुराने events पर follow-ups नहीं
            $table->unsignedSmallInteger('priority')->default(100);
            $table->boolean('stop_processing')->default(true);
            $table->unsignedInteger('cooldown_minutes')->default(0);
            $table->unsignedInteger('runs_count')->default(0);
            $table->unsignedInteger('failures_count')->default(0);
            $table->timestamp('last_run_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['tenant_id', 'trigger', 'is_active', 'priority']);
        });

        Schema::create('automation_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('automation_id')->nullable()->constrained()->nullOnDelete();   // null = system (STOP / START)
            $table->string('trigger', 30);
            $table->string('dedupe_key', 191);
            $table->foreignId('conversation_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('contact_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('lead_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('message_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status', 20);                   // succeeded | partial | skipped | failed
            $table->string('reason', 500)->nullable();
            $table->json('results')->nullable();            // हर action का नतीजा
            $table->timestamp('created_at')->nullable();

            $table->unique(['automation_id', 'dedupe_key']);
            $table->index(['tenant_id', 'created_at']);
            $table->index(['automation_id', 'contact_id', 'status', 'created_at']);
            $table->index(['conversation_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('automation_runs');
        Schema::dropIfExists('automations');
    }
};
