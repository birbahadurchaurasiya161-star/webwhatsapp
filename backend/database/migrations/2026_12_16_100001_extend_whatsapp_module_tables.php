<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WhatsApp module Phase A — सिर्फ़ additive (कोई table / column drop या rename नहीं)।
 * कारण: docs/WHATSAPP_ARCHITECTURE.md §4
 *  - provider column → BSP interface (schema बदले बिना नया provider)
 *  - Embedded Signup / health: token type, scopes, review status, last_error, reconnect notice
 *  - Number register (2-step PIN encrypted), display name / throughput
 *  - contacts.bsuid → WhatsApp usernames (business-scoped user id) के लिए तैयारी
 *  - whatsapp_templates → 24h window के बाहर सिर्फ़ approved templates
 *  - message_status_events → Meta के status webhooks (out-of-order) की history + pricing
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_accounts', function (Blueprint $table) {
            $table->string('provider', 30)->default('meta_cloud')->after('tenant_id');
            $table->string('token_type', 30)->nullable()->after('access_token');
            $table->json('granted_scopes')->nullable()->after('token_expires_at');
            $table->string('timezone_id', 10)->nullable()->after('currency');
            $table->string('message_template_namespace', 100)->nullable()->after('timezone_id');
            $table->string('account_review_status', 20)->nullable()->after('status');
            $table->string('business_verification_status', 30)->nullable()->after('account_review_status');
            $table->timestamp('last_synced_at')->nullable()->after('webhook_subscribed_at');
            $table->string('last_error', 500)->nullable()->after('last_synced_at');
            $table->timestamp('reconnect_notified_at')->nullable()->after('last_error');
        });

        Schema::table('whatsapp_numbers', function (Blueprint $table) {
            $table->string('name_status', 30)->nullable()->after('verified_name');
            $table->string('code_verification_status', 30)->nullable()->after('name_status');
            $table->string('throughput_level', 20)->nullable()->after('messaging_limit_tier');
            $table->string('platform_type', 20)->nullable()->after('throughput_level');
            $table->text('two_step_pin')->nullable()->after('platform_type');      // 🔒 encrypted (model cast)
            $table->timestamp('registered_at')->nullable()->after('two_step_pin');
            $table->timestamp('quality_updated_at')->nullable()->after('quality_rating');
            $table->timestamp('last_synced_at')->nullable()->after('is_default');
        });

        Schema::table('contacts', function (Blueprint $table) {
            // WhatsApp usernames: कुछ webhooks में phone की जगह business-scoped user id
            $table->string('bsuid', 128)->nullable()->after('wa_id');
            $table->unique(['tenant_id', 'bsuid']);
        });

        Schema::create('whatsapp_templates', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('whatsapp_account_id')->constrained()->cascadeOnDelete();
            $table->string('provider_template_id', 64)->nullable();
            $table->string('name', 512);
            $table->string('language', 15);
            $table->string('category', 20);                      // MARKETING | UTILITY | AUTHENTICATION
            $table->string('status', 20)->default('PENDING');    // APPROVED | PENDING | REJECTED | PAUSED | DISABLED …
            $table->string('quality_score', 20)->nullable();
            $table->json('components')->nullable();
            $table->string('rejected_reason', 191)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();

            $table->unique(['whatsapp_account_id', 'name', 'language']);
            $table->index(['tenant_id', 'status']);
            $table->index('provider_template_id');
        });

        Schema::table('messages', function (Blueprint $table) {
            $table->foreignId('template_id')->nullable()->after('campaign_id')->constrained('whatsapp_templates')->nullOnDelete();
            $table->string('media_id', 128)->nullable()->after('media_mime_type');     // provider media id
            $table->unsignedBigInteger('media_size')->nullable()->after('media_id');
            $table->boolean('billable')->nullable()->after('pricing_category');
            $table->index(['tenant_id', 'status']);
        });

        Schema::create('message_status_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('message_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('wa_message_id', 128);
            $table->string('status', 20);
            $table->string('recipient_id', 64)->nullable();
            $table->string('error_code', 20)->nullable();
            $table->string('error_title', 255)->nullable();
            $table->json('pricing')->nullable();
            $table->timestamp('occurred_at')->nullable();          // provider का timestamp
            $table->timestamp('received_at')->useCurrent();

            $table->unique(['wa_message_id', 'status']);          // duplicate webhook बेअसर
            $table->index(['tenant_id', 'occurred_at']);
            $table->index(['message_id', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('message_status_events');

        Schema::table('messages', function (Blueprint $table) {
            $table->dropIndex(['tenant_id', 'status']);
            $table->dropConstrainedForeignId('template_id');
            $table->dropColumn(['media_id', 'media_size', 'billable']);
        });

        Schema::dropIfExists('whatsapp_templates');

        Schema::table('contacts', function (Blueprint $table) {
            $table->dropUnique(['tenant_id', 'bsuid']);
            $table->dropColumn('bsuid');
        });

        Schema::table('whatsapp_numbers', function (Blueprint $table) {
            $table->dropColumn(['name_status', 'code_verification_status', 'throughput_level', 'platform_type', 'two_step_pin', 'registered_at', 'quality_updated_at', 'last_synced_at']);
        });

        Schema::table('whatsapp_accounts', function (Blueprint $table) {
            $table->dropColumn(['provider', 'token_type', 'granted_scopes', 'timezone_id', 'message_template_namespace', 'account_review_status', 'business_verification_status', 'last_synced_at', 'last_error', 'reconnect_notified_at']);
        });
    }
};
