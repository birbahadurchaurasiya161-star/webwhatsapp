<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dashboard की WhatsApp message statistics (Step 30) हर बार "इस business के, इस direction के, इस अवधि के messages"
 * गिनती है। messages सबसे तेज़ बढ़ने वाली table है — बिना इस index के हर dashboard load पूरी tenant के
 * सारे messages पढ़ता। सिर्फ़ index जुड़ा है; कोई column या data नहीं बदला।
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->index(['tenant_id', 'direction', 'created_at'], 'messages_dashboard_index');
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropIndex('messages_dashboard_index');
        });
    }
};
