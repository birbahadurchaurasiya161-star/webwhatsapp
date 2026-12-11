<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Visual flow builder (docs/WHATSAPP_AUTOMATION.md §Flow builder)।
 *
 * नई table क्यों: flow में "Wait" node हो तो run बीच में रुकता है और बाद में (scheduler) वहीं से आगे चलता है।
 * यह "कहाँ रुका, कब आगे बढ़ना है" कहीं store होना चाहिए — automation_runs एक-बार का log है (updated_at भी नहीं),
 * इसलिए अलग table। मौजूदा tables में कोई बदलाव नहीं (automations.graph / definition_version पहले से हैं)।
 *
 * unique(automation_run_id, node_id): एक run एक wait node पर एक ही बार रुके — retry पर दोहराव नहीं।
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('automation_flow_waits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('automation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('automation_run_id')->constrained()->cascadeOnDelete();
            $table->string('node_id', 40);                 // जिस wait node पर रुका
            $table->foreignId('conversation_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('contact_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('lead_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('message_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('resume_at');
            $table->string('status', 20)->default('waiting');   // waiting | resumed | cancelled
            $table->timestamps();

            $table->unique(['automation_run_id', 'node_id']);
            $table->index(['status', 'resume_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('automation_flow_waits');
    }
};
