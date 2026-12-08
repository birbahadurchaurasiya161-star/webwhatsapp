<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * contact_activities 🏢 — एक contact की history (customer UI में timeline)।
 *
 * audit_logs से अलग क्यों: audit_logs security trail है (IP, user-agent, super admin actions) जो
 * customers को नहीं दिखना चाहिए; यह timeline user-facing है और आगे messages / leads के events भी जोड़ेगी।
 * Append-only: सिर्फ़ created_at।
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contact_activities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('contact_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();  // NULL = system
            $table->string('type', 30);                        // created, updated, deleted, restored, imported
            $table->string('description', 255);
            $table->json('changes')->nullable();               // {"email": {"old": "...", "new": "..."}}
            $table->timestamp('created_at')->useCurrent();

            $table->index(['tenant_id', 'contact_id', 'id']);  // timeline: नया पहले
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contact_activities');
    }
};
