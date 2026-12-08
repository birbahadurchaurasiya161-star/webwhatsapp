<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * contacts 🏢 — Contacts Management (Step 14) के लिए:
 *  - company, address: नए fields (पहले table में नहीं थे)
 *  - (tenant_id, email) index: duplicate email की जाँच + email search तेज़।
 *    Unique नहीं — email optional है और soft-deleted contacts से टकराव होता; duplicate जाँच app में।
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            $table->string('company', 150)->nullable()->after('email');
            $table->string('address', 500)->nullable()->after('company');

            $table->index(['tenant_id', 'email']);
        });
    }

    public function down(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            $table->dropIndex(['tenant_id', 'email']);
            $table->dropColumn(['company', 'address']);
        });
    }
};
