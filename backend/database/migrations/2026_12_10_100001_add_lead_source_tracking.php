<?php

use App\Models\Tenant;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Step 16 — Lead Source Tracking
 *
 *  - lead_sources.is_system: default sources (7) delete नहीं होते, सिर्फ़ deactivate
 *  - पुराने workspaces में जो default sources नहीं हैं वो जोड़ो; "Manual" → "Manual Entry"
 *  - leads.utm_source / utm_medium / utm_campaign (ads / campaign tracking)
 *  - Report / filter के indexes
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lead_sources', function (Blueprint $table) {
            $table->boolean('is_system')->default(false)->after('type');
        });

        Schema::table('leads', function (Blueprint $table) {
            $table->string('utm_source', 150)->nullable()->after('lead_source_id');
            $table->string('utm_medium', 150)->nullable()->after('utm_source');
            $table->string('utm_campaign', 150)->nullable()->after('utm_medium');

            $table->index(['tenant_id', 'lead_source_id', 'status']);
            $table->index(['tenant_id', 'utm_source']);
        });

        // Backfill — हर workspace में 7 default sources (slug से पहचान; मौजूदा rows का id वही रहता है)
        $now = now();
        $defaults = collect(Tenant::DEFAULT_LEAD_SOURCES);

        DB::table('lead_sources')->where('slug', 'manual')->where('name', 'Manual')->update(['name' => 'Manual Entry']);
        DB::table('lead_sources')->whereIn('slug', $defaults->pluck('slug'))->update(['is_system' => true]);

        DB::table('tenants')->orderBy('id')->pluck('id')->each(function (int $tenantId) use ($defaults, $now) {
            $existing = DB::table('lead_sources')->where('tenant_id', $tenantId)->pluck('slug')->all();
            $rows = $defaults
                ->reject(fn (array $s) => in_array($s['slug'], $existing, true))
                ->map(fn (array $s) => [
                    'tenant_id' => $tenantId,
                    'name' => $s['name'],
                    'slug' => $s['slug'],
                    'type' => $s['type']->value,
                    'is_system' => true,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->values()->all();

            if ($rows !== []) {
                DB::table('lead_sources')->insert($rows);
            }
        });
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            $table->dropIndex(['tenant_id', 'lead_source_id', 'status']);
            $table->dropIndex(['tenant_id', 'utm_source']);
            $table->dropColumn(['utm_source', 'utm_medium', 'utm_campaign']);
        });

        DB::table('lead_sources')->where('slug', 'manual')->where('name', 'Manual Entry')->update(['name' => 'Manual']);

        Schema::table('lead_sources', function (Blueprint $table) {
            $table->dropColumn('is_system');
        });
        // जोड़े गए default sources रहने देते हैं — उन पर leads हो सकती हैं
    }
};
