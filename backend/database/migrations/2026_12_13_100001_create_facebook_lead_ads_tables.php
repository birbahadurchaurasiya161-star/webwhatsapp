<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Facebook Lead Ads 🏢
 *
 * क्यों नई tables (integrations.settings JSON काफ़ी क्यों नहीं):
 *  - facebook_pages: Meta webhook में सिर्फ़ page_id आता है → उससे tenant(s) ढूँढना indexed lookup चाहिए।
 *    हर page का अपना access token (encrypted) और subscription status।
 *  - facebook_lead_forms: हर form का on/off, auto-assign, गिनती।
 *  - leads.external_source / external_id: Meta webhook retry करता है और "Sync" भी वही leads दोबारा लाता है →
 *    (tenant, source, id) unique = एक Facebook lead कभी दो बार नहीं।
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('facebook_pages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('integration_id')->constrained()->cascadeOnDelete();
            $table->string('page_id', 32);
            $table->string('name', 191);
            $table->text('access_token')->nullable();              // 🔒 encrypted (model cast)
            $table->json('tasks')->nullable();                     // MANAGE, ADVERTISE … (page पर user की भूमिका)
            $table->boolean('is_subscribed')->default(false);      // leadgen webhook चालू?
            $table->timestamp('subscribed_at')->nullable();
            $table->string('status', 20)->default('active');       // active | error | disconnected
            $table->string('last_error', 500)->nullable();
            $table->timestamp('last_lead_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'page_id']);
            $table->index('page_id');                               // webhook routing
        });

        Schema::create('facebook_lead_forms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('facebook_page_id')->constrained()->cascadeOnDelete();
            $table->string('form_id', 32);
            $table->string('name', 191);
            $table->string('fb_status', 20)->nullable();           // ACTIVE | ARCHIVED … (Meta की तरफ़)
            $table->boolean('is_enabled')->default(true);          // CRM में import हो?
            $table->foreignId('assigned_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('leads_count')->default(0);
            $table->unsignedInteger('duplicates_count')->default(0);
            $table->timestamp('last_lead_at')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();

            $table->unique(['facebook_page_id', 'form_id']);
            $table->index(['tenant_id', 'form_id']);
        });

        Schema::table('leads', function (Blueprint $table) {
            $table->string('external_source', 30)->nullable()->after('utm_campaign');   // facebook_lead_ads
            $table->string('external_id', 64)->nullable()->after('external_source');    // Meta leadgen_id
            $table->unique(['tenant_id', 'external_source', 'external_id']);
        });
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropUnique(['tenant_id', 'external_source', 'external_id']);
            $table->dropColumn(['external_source', 'external_id']);
        });
        Schema::dropIfExists('facebook_lead_forms');
        Schema::dropIfExists('facebook_pages');
    }
};
