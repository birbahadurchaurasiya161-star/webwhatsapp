<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * system_settings 🌐 — Super Admin panel से बदली जाने वाली platform settings (key → JSON value)।
 *
 * नई table क्यों: अब तक settings सिर्फ़ config/.env में थीं, जिन्हें बदलने के लिए server पर
 * deploy करना पड़ता है। Admin panel से runtime पर बदलने के लिए DB में जगह चाहिए।
 * किसी मौजूदा table में कोई बदलाव नहीं। Secrets (API keys, passwords) यहाँ कभी नहीं — वो .env में ही।
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('system_settings', function (Blueprint $table) {
            $table->id();
            $table->string('key', 100)->unique();
            $table->json('value')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('system_settings');
    }
};
