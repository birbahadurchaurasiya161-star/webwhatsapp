<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * team_invitations 🏢 — Tenant Admin ने किसे, किस role पर invite किया।
 *
 * नई table क्यों (tenant_users.status = 'invited' काफ़ी क्यों नहीं):
 *  - tenant_users में user_id ज़रूरी है — जिसका account ही नहीं, उसके लिए बिना password का
 *    "खाली" User बनाना पड़ता (login/password-reset में गड़बड़ी, गलत email पर ghost accounts)।
 *  - Invite का token, expiry और "किसने भेजा" अलग रखना साफ़ है; accept होने पर ही membership बनती है।
 *
 * Token कभी plain save नहीं होता — सिर्फ़ SHA-256 hash (DB leak हो तो भी link काम न आए)।
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('team_invitations', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('email', 191);
            $table->string('name', 100)->nullable();
            // Role मिटाने से पहले controller pending invites जाँचता है; restrict = दूसरी दीवार
            $table->foreignId('role_id')->constrained()->restrictOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->foreignId('invited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('expires_at');
            $table->timestamp('accepted_at')->nullable();
            $table->foreignId('accepted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('last_sent_at')->nullable();
            $table->timestamps();

            // "इस workspace में इस email का pending invite" — हर invite पर यही query
            $table->index(['tenant_id', 'email', 'accepted_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('team_invitations');
    }
};
