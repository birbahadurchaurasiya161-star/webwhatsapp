<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Team Inbox (Step 27): conversation के internal notes — सिर्फ़ team को दिखते हैं, customer को कभी नहीं भेजे जाते।
 *
 * क्यों नई table: notes messages नहीं हैं (WhatsApp पर नहीं जाते, status / wamid नहीं), इनका अपना author
 * और delete नियम है। messages table में रखने से "भेजा गया" और "internal" मिल जाते — इसलिए अलग।
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conversation_notes', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->text('body');
            $table->timestamps();

            $table->index(['conversation_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conversation_notes');
    }
};
