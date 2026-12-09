<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Image Template Editor (Step 33) — designs 🏢
 *
 * क्यों नई table: Step 32 का tenant_assets एक तैयार (flat) फ़ाइल रखता है — उसे बाद में edit नहीं किया जा सकता।
 * Editor को editable document चाहिए (text, images, logo, background, size) जिसे बार-बार खोला / बदला जाए।
 * इसलिए design का JSON document यहाँ, और export हुई image चाहें तो tenant_assets में (पहले जैसा)।
 * कोई पुरानी table नहीं बदली।
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('designs', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 150);
            $table->unsignedSmallInteger('width');
            $table->unsignedSmallInteger('height');
            $table->json('document');                                   // background + elements (text / image / shape)
            $table->foreignId('library_asset_id')->nullable()->constrained()->nullOnDelete();  // किस template से शुरू हुआ
            $table->string('thumbnail_path', 500)->nullable();          // छोटा JPEG preview (private disk)
            $table->unsignedInteger('version')->default(1);             // हर save पर +1 (दो tabs में overwrite से बचाव)
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['tenant_id', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('designs');
    }
};
