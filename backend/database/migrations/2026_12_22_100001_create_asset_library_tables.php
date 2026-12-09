<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Free Assets + Templates Library (Step 32) — 3 नई tables, पुरानी कोई table नहीं बदली।
 *
 *  - asset_sources 🌐  हर source (Pexels / Unsplash / Pixabay / Google Fonts / Lucide / अपने templates) की
 *                      license जानकारी + "कब, किसने verify की" + API rules। Verify हुए बिना source चालू नहीं हो सकता।
 *  - library_assets 🌐  Platform-wide library (super admin curate करता है): fonts, templates, admin-uploaded images।
 *                      हर row पर source URL + license; status pending | approved | disabled।
 *  - tenant_assets 🏢  हर workspace के अपने assets (upload / stock से saved / template से बना design)।
 *                      tenant_id से पूरी तरह अलग; upload पर rights confirmation ज़रूरी।
 *
 * Global और tenant data अलग tables में इसलिए रखा कि tenant scope (BelongsToTenant) कभी nullable tenant_id
 * पर निर्भर न रहे — एक workspace का asset दूसरे को query से भी न दिखे।
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('asset_sources', function (Blueprint $table) {
            $table->id();
            $table->string('key', 40)->unique();                       // pexels | unsplash | pixabay | google_fonts | lucide | platform
            $table->string('name', 100);
            $table->string('kind', 20);                                // stock_api | bundled | platform
            $table->json('asset_types');                               // ["image"] / ["image","illustration"] / ["font"] / ["icon"] ...
            $table->string('website_url', 500);
            $table->string('license_name', 150);
            $table->string('license_url', 500);
            $table->text('license_summary');
            $table->boolean('commercial_use')->default(false);
            $table->boolean('attribution_required')->default(false);  // license या API terms में से कोई भी माँगे
            $table->json('restrictions')->nullable();                  // ["Don't sell unaltered copies", ...]
            $table->json('api_rules')->nullable();                     // hotlink / download trigger / rate limit ...
            $table->string('storage_mode', 20);                        // hotlink | download | bundled
            $table->timestamp('license_verified_at')->nullable();
            $table->timestamp('api_terms_verified_at')->nullable();    // सिर्फ़ stock_api के लिए ज़रूरी
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('verification_notes')->nullable();
            $table->boolean('is_enabled')->default(false);
            $table->timestamps();
        });

        Schema::create('library_assets', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('asset_source_id')->constrained()->restrictOnDelete();
            $table->string('type', 30);                                // image | illustration | font | banner_template | social_template | whatsapp_template
            $table->string('title', 150);
            $table->string('description', 500)->nullable();
            $table->json('tags')->nullable();
            $table->string('source_url', 1000);                        // जहाँ से आया (हर asset पर ज़रूरी)
            $table->string('source_asset_id', 100)->nullable();
            $table->string('author_name', 150)->nullable();
            $table->string('author_url', 1000)->nullable();
            $table->string('license_name', 150);
            $table->string('license_url', 1000);
            $table->string('attribution_text', 300)->nullable();
            $table->boolean('commercial_use')->default(true);
            $table->string('file_path', 500)->nullable();              // admin upload (private disk)
            $table->string('mime_type', 100)->nullable();
            $table->unsignedInteger('file_size')->nullable();
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->json('content')->nullable();                       // template layout / font family + variants
            $table->string('status', 20)->default('pending');          // pending | approved | disabled
            $table->string('status_reason', 500)->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['status', 'type']);
        });

        Schema::create('tenant_assets', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('origin', 20);                              // upload | stock | design
            $table->foreignId('asset_source_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('library_asset_id')->nullable()->constrained()->nullOnDelete();  // design किस template से बना
            $table->string('type', 30);                                // image | illustration | design
            $table->string('title', 150);
            $table->json('tags')->nullable();
            $table->string('source_url', 1000)->nullable();
            $table->string('source_asset_id', 100)->nullable();
            $table->string('author_name', 150)->nullable();
            $table->string('author_url', 1000)->nullable();
            $table->string('license_type', 30);                        // own | licensed | stock | platform_template
            $table->string('license_name', 150);
            $table->string('license_url', 1000)->nullable();
            $table->string('attribution_text', 300)->nullable();
            $table->timestamp('rights_confirmed_at')->nullable();
            $table->foreignId('rights_confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('file_path', 500)->nullable();              // हमारा private disk (upload / Pexels / design)
            $table->string('external_url', 1000)->nullable();          // Unsplash: API terms के हिसाब से hotlink
            $table->string('thumbnail_url', 1000)->nullable();
            $table->string('mime_type', 100)->nullable();
            $table->unsignedInteger('file_size')->nullable();
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->json('content')->nullable();                       // design: template के text values + इस्तेमाल हुए assets
            $table->string('status', 20)->default('pending');          // pending | approved | disabled
            $table->string('status_reason', 500)->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['tenant_id', 'status', 'type']);
            $table->index(['tenant_id', 'asset_source_id', 'source_asset_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_assets');
        Schema::dropIfExists('library_assets');
        Schema::dropIfExists('asset_sources');
    }
};
