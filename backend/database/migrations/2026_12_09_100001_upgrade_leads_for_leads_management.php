<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Leads Management (Step 15) — leads table का upgrade।
 *
 *  - Lead की अपनी जानकारी (name, phone, email, company, requirement) — अब lead बिना contact के भी बन सकती है;
 *    contact "Convert" पर बनता/जुड़ता है (इसलिए contact_id nullable, contact हटे तो lead बनी रहे)
 *  - title → requirement (text) — एक ही अर्थ के दो fields नहीं
 *  - Status नाम: proposal → interested, won → converted; won_at → converted_at
 *  - Follow-up + reminder: follow_up_at, reminder_at, reminder_sent_at
 *  - created_by: reminder किसे जाए (assign न हो तो बनाने वाले को)
 *  - पुराना leads.notes → lead_notes table (अगली migration में बनती है, यहाँ data move)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->string('name', 150)->nullable()->after('lead_source_id');
            $table->string('phone', 20)->nullable()->after('name');
            $table->string('email', 191)->nullable()->after('phone');
            $table->string('company', 150)->nullable()->after('email');
            $table->text('requirement')->nullable()->after('company');
            $table->timestamp('follow_up_at')->nullable()->after('expected_close_date');
            $table->timestamp('reminder_at')->nullable()->after('follow_up_at');
            $table->timestamp('reminder_sent_at')->nullable()->after('reminder_at');
            $table->foreignId('created_by')->nullable()->after('team_id')->constrained('users')->nullOnDelete();
        });

        // contact_id: NOT NULL + cascade → nullable + nullOnDelete
        Schema::table('leads', function (Blueprint $table) {
            $table->dropForeign(['contact_id']);
        });
        Schema::table('leads', function (Blueprint $table) {
            $table->unsignedBigInteger('contact_id')->nullable()->change();
            $table->foreign('contact_id')->references('id')->on('contacts')->nullOnDelete();
            $table->renameColumn('won_at', 'converted_at');
        });

        // पुराना data: contact की जानकारी lead पर, title → requirement, status नाम
        DB::table('leads')->join('contacts', 'contacts.id', '=', 'leads.contact_id')->update([
            'leads.name' => DB::raw('contacts.name'),
            'leads.phone' => DB::raw('contacts.phone'),
            'leads.email' => DB::raw('contacts.email'),
            'leads.company' => DB::raw('contacts.company'),
        ]);
        DB::table('leads')->update(['requirement' => DB::raw('title')]);
        DB::table('leads')->where('status', 'proposal')->update(['status' => 'interested']);
        DB::table('leads')->where('status', 'won')->update(['status' => 'converted']);

        Schema::table('leads', function (Blueprint $table) {
            $table->dropColumn('title');
            $table->index(['tenant_id', 'follow_up_at']);
            $table->index(['tenant_id', 'phone']);
            $table->index(['reminder_at', 'reminder_sent_at']);   // reminder command
        });
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->string('title', 191)->default('')->after('lead_source_id');
        });
        DB::table('leads')->update(['title' => DB::raw("LEFT(COALESCE(requirement, name, 'Lead'), 191)")]);
        DB::table('leads')->where('status', 'interested')->update(['status' => 'proposal']);
        DB::table('leads')->where('status', 'converted')->update(['status' => 'won']);

        Schema::table('leads', function (Blueprint $table) {
            $table->dropIndex(['tenant_id', 'follow_up_at']);
            $table->dropIndex(['tenant_id', 'phone']);
            $table->dropIndex(['reminder_at', 'reminder_sent_at']);
            $table->dropConstrainedForeignId('created_by');
            $table->dropColumn(['name', 'phone', 'email', 'company', 'requirement', 'follow_up_at', 'reminder_at', 'reminder_sent_at']);
            $table->renameColumn('converted_at', 'won_at');
            $table->dropForeign(['contact_id']);
        });
        // बिना contact वाली leads पुराने schema (contact_id NOT NULL) में नहीं रह सकतीं
        DB::table('leads')->whereNull('contact_id')->delete();
        Schema::table('leads', function (Blueprint $table) {
            $table->unsignedBigInteger('contact_id')->nullable(false)->change();
            $table->foreign('contact_id')->references('id')->on('contacts')->cascadeOnDelete();
        });
    }
};
