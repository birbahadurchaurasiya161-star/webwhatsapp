<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * YouTube Lead Tracking 🏢
 *
 *  - youtube_channels: tenant का जुड़ा channel (Google OAuth tokens encrypted) + 30 दिन तक valid आँकड़े
 *  - tracking_links: video description / pinned comment / Shorts में डालने वाला short link (UTM + destination)
 *  - tracking_link_clicks: हर click का random click id — website form उसी id से lead को link से जोड़ता है
 *    (कोई IP / device id / पहचान save नहीं)
 *  - website_forms: website से leads लेने का public key (हर tenant का अलग)
 *
 * leads table नहीं बदली: utm_content / click जानकारी custom_attributes.tracking में।
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('youtube_channels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('channel_id', 64);
            $table->string('title', 191);
            $table->string('custom_url', 191)->nullable();
            $table->string('thumbnail_url', 1000)->nullable();
            $table->string('uploads_playlist_id', 64)->nullable();
            $table->text('access_token')->nullable();          // 🔒 encrypted
            $table->text('refresh_token')->nullable();         // 🔒 encrypted
            $table->timestamp('token_expires_at')->nullable();
            $table->json('scopes')->nullable();
            $table->string('status', 20)->default('active');   // active | error
            $table->string('last_error', 500)->nullable();
            $table->json('statistics')->nullable();            // subscribers, views, videos (≤30 दिन पुराने)
            $table->timestamp('stats_synced_at')->nullable();
            $table->timestamp('reconnect_notified_at')->nullable();
            $table->foreignId('connected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'channel_id']);
        });

        Schema::create('tracking_links', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('code', 16)->unique();               // public short code (/t/{code})
            $table->string('name', 150);
            $table->string('platform', 20)->default('youtube');
            $table->foreignId('youtube_channel_id')->nullable()->constrained()->nullOnDelete();
            $table->string('youtube_video_id', 20)->nullable();
            $table->string('video_title', 191)->nullable();
            $table->string('placement', 30)->default('description');  // description | pinned_comment | shorts | community | end_screen | ads | other
            $table->string('destination_url', 2000);
            $table->string('utm_source', 100)->default('youtube');
            $table->string('utm_medium', 100)->nullable();
            $table->string('utm_campaign', 150)->nullable();
            $table->string('utm_content', 150)->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('clicks_count')->default(0);
            $table->unsignedInteger('leads_count')->default(0);
            $table->timestamp('last_click_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['tenant_id', 'platform', 'utm_campaign']);
            $table->index(['tenant_id', 'youtube_video_id']);
        });

        Schema::create('tracking_link_clicks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('tracking_link_id')->constrained()->cascadeOnDelete();
            $table->string('click_id', 26)->unique();            // ULID → ?ytc=
            $table->string('referrer_host', 191)->nullable();    // youtube.com / m.youtube.com …
            $table->boolean('is_mobile')->default(false);
            $table->foreignId('lead_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('clicked_at');

            $table->index(['tracking_link_id', 'clicked_at']);
            $table->index(['tenant_id', 'clicked_at']);
        });

        Schema::create('website_forms', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('public_key', 40)->unique();          // website में दिखता है — secret नहीं
            $table->string('name', 150);
            $table->json('allowed_domains')->nullable();         // खाली = कोई भी
            $table->boolean('is_active')->default(true);
            $table->foreignId('assigned_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('redirect_url', 2000)->nullable();    // साधारण HTML form submit के बाद
            $table->unsignedInteger('submissions_count')->default(0);
            $table->timestamp('last_submission_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('website_forms');
        Schema::dropIfExists('tracking_link_clicks');
        Schema::dropIfExists('tracking_links');
        Schema::dropIfExists('youtube_channels');
    }
};
