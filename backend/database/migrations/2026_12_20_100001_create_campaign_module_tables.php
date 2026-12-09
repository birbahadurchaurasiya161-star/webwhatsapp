<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WhatsApp Campaigns (Step 29)।
 *
 * campaigns / campaign_recipients / messages.campaign_id पहले से हैं (Step 3 schema) — उन्हीं को बढ़ाया, नया नहीं बनाया।
 * क्यों बदलाव:
 *  - contact_lists + contact_list_members (नई): "Contact list चुनो" के लिए — अभी contacts को group करने का
 *    कोई तरीका नहीं था। Static list (members खुद जोड़े / import), many-to-many।
 *  - contacts.marketing_opted_out_at: Meta error 131050 = customer ने WhatsApp में इस business के marketing
 *    messages बंद किए। यह पूरा opt-out नहीं (utility / service messages अब भी ठीक), इसलिए अलग column।
 *  - campaigns: template_id / category (approved template से जुड़ाव; MARKETING नियम अलग), rate_per_minute
 *    (sending queue की रफ़्तार), pause_reason / paused_at / canceled_at (pause-resume + auto-pause कारण),
 *    skipped_count (policy से बाहर रखे contacts)।
 *  - campaign_recipients: skip_reason (क्यों नहीं भेजा), error_message (Meta का कारण), replied_at।
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contact_lists', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('description', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['tenant_id', 'name']);
        });

        Schema::create('contact_list_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('contact_list_id')->constrained()->cascadeOnDelete();
            $table->foreignId('contact_id')->constrained()->cascadeOnDelete();
            $table->foreignId('added_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->unique(['contact_list_id', 'contact_id']);
            $table->index(['contact_id']);
        });

        Schema::table('contacts', function (Blueprint $table) {
            $table->timestamp('marketing_opted_out_at')->nullable()->after('opted_out_at');
        });

        Schema::table('campaigns', function (Blueprint $table) {
            $table->foreignId('template_id')->nullable()->after('whatsapp_number_id')->constrained('whatsapp_templates')->nullOnDelete();
            $table->string('template_category', 20)->nullable()->after('template_language');
            $table->unsignedSmallInteger('rate_per_minute')->default(60)->after('scheduled_at');
            $table->string('pause_reason', 500)->nullable()->after('status');
            $table->timestamp('paused_at')->nullable()->after('started_at');
            $table->timestamp('canceled_at')->nullable()->after('completed_at');
            $table->unsignedInteger('skipped_count')->default(0)->after('failed_count');
            $table->foreignId('updated_by')->nullable()->after('created_by')->constrained('users')->nullOnDelete();
        });

        Schema::table('campaign_recipients', function (Blueprint $table) {
            $table->string('skip_reason', 40)->nullable()->after('status');
            $table->string('error_message', 500)->nullable()->after('error_code');
            $table->timestamp('replied_at')->nullable()->after('read_at');

            $table->index(['tenant_id', 'contact_id', 'sent_at']);   // frequency cap / reply tracking
        });
    }

    public function down(): void
    {
        Schema::table('campaign_recipients', function (Blueprint $table) {
            // MySQL tenant_id foreign key के लिए अब इसी composite index का इस्तेमाल करता है (अपना implicit index हटा देता है) —
            // पहले tenant_id का अपना index वापस, फिर composite हटाओ (वरना error 1553)
            $table->index('tenant_id', 'campaign_recipients_tenant_id_foreign');
            $table->dropIndex(['tenant_id', 'contact_id', 'sent_at']);
            $table->dropColumn(['skip_reason', 'error_message', 'replied_at']);
        });
        Schema::table('campaigns', function (Blueprint $table) {
            $table->dropConstrainedForeignId('template_id');
            $table->dropConstrainedForeignId('updated_by');
            $table->dropColumn(['template_category', 'rate_per_minute', 'pause_reason', 'paused_at', 'canceled_at', 'skipped_count']);
        });
        Schema::table('contacts', function (Blueprint $table) {
            $table->dropColumn('marketing_opted_out_at');
        });
        Schema::dropIfExists('contact_list_members');
        Schema::dropIfExists('contact_lists');
    }
};
