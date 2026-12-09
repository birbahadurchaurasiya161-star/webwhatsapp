<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Instagram Messaging 🏢
 *
 * क्यों अलग tables (मौजूदा conversations / messages क्यों नहीं):
 *  - conversations.whatsapp_number_id और messages.whatsapp_number_id NOT NULL हैं, contacts.phone NOT NULL + unique —
 *    Instagram user के पास phone नहीं, सिर्फ़ IGSID (Instagram-scoped id) होता है।
 *  - WhatsApp की tables / code (24h window, wa_message_id, pricing) बदलना जोखिम भरा; अलग tables = WhatsApp पर कोई असर नहीं।
 *  - आगे unified inbox दोनों को एक API में दिखा सकता है।
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('instagram_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('ig_user_id', 32);                       // Professional account id (webhook entry.id)
            $table->string('app_scoped_id', 32)->nullable();        // /me id (deauthorize / deletion callbacks)
            $table->string('username', 100);
            $table->string('name', 191)->nullable();
            $table->string('account_type', 20)->nullable();         // BUSINESS | MEDIA_CREATOR
            $table->string('profile_picture_url', 1000)->nullable();
            $table->text('access_token')->nullable();               // 🔒 encrypted (model cast)
            $table->timestamp('token_expires_at')->nullable();
            $table->timestamp('token_refreshed_at')->nullable();
            $table->json('scopes')->nullable();
            $table->boolean('is_subscribed')->default(false);
            $table->string('status', 20)->default('active');        // active | error | disconnected
            $table->string('last_error', 500)->nullable();
            $table->timestamp('reconnect_notified_at')->nullable();
            $table->boolean('auto_create_leads')->default(true);
            $table->foreignId('assigned_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('connected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('last_webhook_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'ig_user_id']);
            $table->index('ig_user_id');                             // webhook routing
            $table->index('app_scoped_id');
        });

        Schema::create('instagram_conversations', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('instagram_account_id')->constrained()->cascadeOnDelete();
            $table->string('igsid', 64);                             // customer का Instagram-scoped id
            $table->string('username', 100)->nullable();
            $table->string('name', 191)->nullable();
            $table->foreignId('lead_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('contact_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('assigned_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 20)->default('open');           // open | closed
            $table->json('referral')->nullable();                    // ig.me link / ad (पहली बार)
            $table->timestamp('last_message_at')->nullable();
            $table->string('last_message_preview', 255)->nullable();
            $table->timestamp('last_inbound_at')->nullable();        // 24h reply window
            $table->unsignedInteger('unread_count')->default(0);
            $table->timestamp('profile_fetched_at')->nullable();
            $table->timestamps();

            $table->unique(['instagram_account_id', 'igsid']);
            $table->index(['tenant_id', 'last_message_at']);
            $table->index(['tenant_id', 'assigned_user_id']);
        });

        Schema::create('instagram_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('instagram_conversation_id')->constrained()->cascadeOnDelete();
            $table->string('mid', 255)->nullable();                  // Meta message id
            $table->string('direction', 10);                         // in | out
            $table->string('type', 30)->default('text');             // text | image | video | audio | file | share | story_mention | story_reply | reel | postback | unsupported
            $table->text('body')->nullable();
            $table->json('attachments')->nullable();
            $table->json('reactions')->nullable();
            $table->boolean('is_deleted')->default(false);
            $table->foreignId('sent_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 20)->default('received');       // received | queued | sent | failed | read
            $table->string('error', 500)->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamps();

            $table->unique(['instagram_conversation_id', 'mid']);    // webhook retry → duplicate नहीं
            $table->index(['tenant_id', 'instagram_conversation_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('instagram_messages');
        Schema::dropIfExists('instagram_conversations');
        Schema::dropIfExists('instagram_accounts');
    }
};
