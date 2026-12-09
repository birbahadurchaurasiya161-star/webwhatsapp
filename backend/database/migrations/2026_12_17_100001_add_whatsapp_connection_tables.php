<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WhatsApp Cloud API connection (Prompt 23)। कारण:
 *  - access_token nullable: Disconnect पर token DB से पूरी तरह मिटाना है, पर पुरानी conversations / messages
 *    के लिए account row (soft delete) रहनी चाहिए। NOT NULL के साथ token मिटाना संभव नहीं।
 *  - connection_method: manual (Meta dashboard token / test setup) बनाम embedded_signup (बाद में)।
 *  - last_health_check_at: "Last checked" UI + daily health check।
 *  - whatsapp_numbers.is_test_number: Meta test number (सिर्फ़ 5 verified recipients, production नहीं)।
 *  - whatsapp_api_logs: API errors / management calls का tenant-wise log (कोई token / message body नहीं), 30 दिन।
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_accounts', function (Blueprint $table) {
            $table->text('access_token')->nullable()->change();
            $table->string('connection_method', 20)->default('manual')->after('provider');
            $table->timestamp('last_health_check_at')->nullable()->after('last_synced_at');
        });

        Schema::table('whatsapp_numbers', function (Blueprint $table) {
            $table->boolean('is_test_number')->default(false)->after('platform_type');
        });

        Schema::create('whatsapp_api_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('whatsapp_account_id')->nullable()->constrained()->nullOnDelete();
            $table->string('operation', 50);                 // connect, health_check, send, register_number …
            $table->string('method', 10);
            $table->string('endpoint', 255);                 // path only — कोई token / query secret नहीं
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->boolean('success');
            $table->string('error_kind', 20)->nullable();
            $table->string('error_code', 20)->nullable();
            $table->string('error_message', 500)->nullable();
            $table->string('fbtrace_id', 64)->nullable();    // Meta support के लिए
            $table->unsignedInteger('duration_ms')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['tenant_id', 'created_at']);
            $table->index(['whatsapp_account_id', 'created_at']);
            $table->index(['tenant_id', 'success', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_api_logs');

        Schema::table('whatsapp_numbers', function (Blueprint $table) {
            $table->dropColumn('is_test_number');
        });

        Schema::table('whatsapp_accounts', function (Blueprint $table) {
            $table->dropColumn(['connection_method', 'last_health_check_at']);
        });
        // access_token को फिर NOT NULL नहीं करते — disconnected rows में null होगा और rollback टूटेगा
    }
};
