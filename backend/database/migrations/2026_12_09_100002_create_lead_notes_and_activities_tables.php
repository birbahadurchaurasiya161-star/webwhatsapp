<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * lead_notes 🏢 — lead पर team के notes (लिखने वाला + समय; अपना note edit/delete)
 * lead_activities 🏢 — lead की timeline (append-only): created, updated, status_changed, assigned,
 *                      follow_up_set, note_added, converted, reminder_sent, deleted
 * contacts.customer_since — lead "Customer" में convert हुई तो कब से customer
 *
 * पुराना leads.notes (एक text field) → lead_notes की पहली row, फिर column हटता है।
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lead_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('lead_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->text('body');
            $table->timestamps();

            $table->index(['tenant_id', 'lead_id', 'id']);
        });

        Schema::create('lead_activities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('lead_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();   // NULL = system
            $table->string('type', 30);
            $table->string('description', 255);
            $table->json('changes')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['tenant_id', 'lead_id', 'id']);
        });

        DB::table('leads')->whereNotNull('notes')->where('notes', '!=', '')->orderBy('id')
            ->each(function (object $lead): void {
                DB::table('lead_notes')->insert([
                    'tenant_id' => $lead->tenant_id,
                    'lead_id' => $lead->id,
                    'user_id' => null,
                    'body' => $lead->notes,
                    'created_at' => $lead->updated_at ?? now(),
                    'updated_at' => $lead->updated_at ?? now(),
                ]);
            });

        Schema::table('leads', function (Blueprint $table) {
            $table->dropColumn('notes');
        });

        Schema::table('contacts', function (Blueprint $table) {
            $table->timestamp('customer_since')->nullable()->after('source');
        });
    }

    public function down(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            $table->dropColumn('customer_since');
        });
        Schema::table('leads', function (Blueprint $table) {
            $table->text('notes')->nullable()->after('lost_reason');
        });
        Schema::dropIfExists('lead_activities');
        Schema::dropIfExists('lead_notes');
    }
};
