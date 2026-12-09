<?php

use App\Models\AssetSource;
use App\Models\AuditLog;
use App\Models\LibraryAsset;
use App\Models\Role;
use App\Models\TenantAsset;
use App\Models\User;
use Database\Seeders\AssetLibrarySeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/*
|--------------------------------------------------------------------------
| Free assets + templates library (Step 32)
|--------------------------------------------------------------------------
| Stock APIs Http::fake से। कोई source बिना verification / admin enable के इस्तेमाल नहीं होता।
*/

function assetAdmin(): User
{
    $admin = User::factory()->create(['email' => 'assets-root@platform.test']);
    $admin->forceFill(['is_super_admin' => true])->save();

    return $admin->fresh();
}

function pngBytes(int $w = 40, int $h = 30): string
{
    $file = UploadedFile::fake()->image('x.png', $w, $h);

    return (string) file_get_contents($file->getRealPath());
}

function pexelsPhoto(int $id): array
{
    return [
        'id' => $id, 'width' => 4000, 'height' => 3000, 'url' => "https://www.pexels.com/photo/shop-{$id}/",
        'photographer' => 'Asha Rao', 'photographer_url' => 'https://www.pexels.com/@asha',
        'alt' => 'Shop counter', 'src' => [
            'original' => "https://images.pexels.com/photos/{$id}/o.jpeg", 'large2x' => "https://images.pexels.com/photos/{$id}/l2.jpeg",
            'large' => "https://images.pexels.com/photos/{$id}/l.jpeg", 'medium' => "https://images.pexels.com/photos/{$id}/m.jpeg",
        ],
    ];
}

function enableSource(string $key): AssetSource
{
    $source = AssetSource::byKey($key);
    $source->forceFill(['is_enabled' => true, 'api_terms_verified_at' => $source->api_terms_verified_at ?? now()])->save();

    return $source;
}

beforeEach(function () {
    $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);
    $this->seed([PermissionSeeder::class, RoleSeeder::class, AssetLibrarySeeder::class]);
    Storage::fake('local');
    config([
        'assets.providers.pexels.key' => 'test-pexels-key',
        'assets.providers.unsplash.key' => 'test-unsplash-key',
        'assets.providers.pixabay.key' => 'test-pixabay-key',
    ]);

    [$this->owner, $this->shop] = createTenantMember('owner@shop.test', 'Shop');
    [$this->manager] = createTenantMember('manager@shop.test', 'Shop', Role::MANAGER, $this->shop);
    [$this->agent] = createTenantMember('agent@shop.test', 'Shop', Role::AGENT, $this->shop);
    [$this->other, $this->otherShop] = createTenantMember('owner@other.test', 'Other');

    $this->http = [];
    Http::fake(function (HttpRequest $request) {
        $this->http[] = $request;
        $url = $request->url();

        return match (true) {
            str_starts_with($url, 'https://api.pexels.com/v1/search') => Http::response(['total_results' => 1, 'photos' => [pexelsPhoto(101)], 'next_page' => null]),
            str_starts_with($url, 'https://api.pexels.com/v1/photos/101') => Http::response(pexelsPhoto(101)),
            str_starts_with($url, 'https://api.pexels.com/v1/photos/') => Http::response(['error' => 'Not found'], 404),
            str_starts_with($url, 'https://images.pexels.com/') => Http::response(pngBytes(), 200, ['Content-Type' => 'image/png']),
            str_starts_with($url, 'https://api.unsplash.com/photos/abc123/download') => Http::response(['url' => 'https://images.unsplash.com/x']),
            str_starts_with($url, 'https://api.unsplash.com/photos/abc123') => Http::response([
                'id' => 'abc123', 'width' => 3000, 'height' => 2000, 'alt_description' => 'Tea stall',
                'urls' => ['regular' => 'https://images.unsplash.com/photo-1?ixid=K&w=1080', 'small' => 'https://images.unsplash.com/photo-1?ixid=K&w=400'],
                'links' => ['html' => 'https://unsplash.com/photos/abc123', 'download_location' => 'https://api.unsplash.com/photos/abc123/download?ixid=K'],
                'user' => ['name' => 'Ravi K', 'links' => ['html' => 'https://unsplash.com/@ravik']],
            ]),
            default => Http::response(['unexpected' => $url], 500),
        };
    });
});

/*
| Sources, licenses, verification
*/

it('seeds verified sources but keeps stock APIs off and Pixabay API terms unverified', function () {
    $pixabay = AssetSource::byKey('pixabay');
    expect($pixabay->license_verified_at)->not->toBeNull()
        ->and($pixabay->api_terms_verified_at)->toBeNull()
        ->and($pixabay->is_enabled)->toBeFalse()
        ->and(AssetSource::byKey('pexels')->is_enabled)->toBeFalse()
        ->and(AssetSource::byKey('unsplash')->storage_mode)->toBe('hotlink');

    $res = $this->actingAs($this->agent, 'web')->getJson('/api/v1/assets/library')->assertOk();
    expect($res->json('templates'))->toHaveCount(9)
        ->and($res->json('fonts'))->toHaveCount(12)
        ->and(collect($res->json('templates'))->pluck('type')->unique()->sort()->values()->all())->toBe(['banner_template', 'social_template', 'whatsapp_template'])
        ->and($res->json('fonts.0.license_name'))->toBe('SIL Open Font License 1.1')
        ->and($res->json('can'))->toBe(['upload' => false, 'manage' => false]);

    $sources = collect($res->json('sources'))->keyBy('key');
    expect($sources['pexels']['available'])->toBeFalse()
        ->and($sources['pixabay']['verified'])->toBeFalse()
        ->and($sources['google_fonts']['available'])->toBeTrue()
        ->and($res->getContent())->not->toContain('test-pexels-key');

    // Seeder दोबारा चलाने पर admin के फ़ैसले नहीं बदलते
    AssetSource::byKey('pexels')->forceFill(['is_enabled' => true])->save();
    $this->seed(AssetLibrarySeeder::class);
    expect(AssetSource::byKey('pexels')->is_enabled)->toBeTrue()->and(LibraryAsset::count())->toBe(21);
});

it('lets only super admins verify and enable sources, with blockers', function () {
    $this->actingAs($this->owner, 'web')->patchJson('/api/v1/admin/asset-sources/pexels', ['action' => 'enable'])->assertForbidden();

    $admin = assetAdmin();
    freshBrowser();
    $this->actingAs($admin, 'web');

    // Pixabay: API terms verify नहीं → enable नहीं
    $this->patchJson('/api/v1/admin/asset-sources/pixabay', ['action' => 'enable'])
        ->assertUnprocessable()->assertJsonPath('errors.action.0', 'Cannot enable: API terms not verified.');

    // Verification के लिए official URL वाला note ज़रूरी
    $this->patchJson('/api/v1/admin/asset-sources/pixabay', ['action' => 'verify_api_terms', 'notes' => 'looks fine'])
        ->assertUnprocessable()->assertJsonValidationErrors('notes');
    $this->patchJson('/api/v1/admin/asset-sources/pixabay', ['action' => 'verify_api_terms', 'notes' => 'Read https://pixabay.com/api/docs/ — downloads to own server, 24h cache'])->assertOk();
    $this->patchJson('/api/v1/admin/asset-sources/pixabay', ['action' => 'enable'])->assertOk()->assertJsonPath('data.available', true);
    expect(AssetSource::byKey('pixabay')->verified_by)->toBe($admin->id);

    // Key न हो तो enable नहीं
    config(['assets.providers.pexels.key' => null]);
    $this->patchJson('/api/v1/admin/asset-sources/pexels', ['action' => 'enable'])
        ->assertUnprocessable()->assertJsonPath('errors.action.0', 'Cannot enable: API key not set on the server.');

    // Unverify → बंद
    $this->patchJson('/api/v1/admin/asset-sources/pixabay', ['action' => 'unverify', 'notes' => 'License changed'])->assertOk();
    expect(AssetSource::byKey('pixabay')->isAvailable())->toBeFalse();

    $sources = collect($this->getJson('/api/v1/admin/asset-sources')->assertOk()->json('data'))->keyBy('key');
    expect($sources['pexels']['configured'])->toBeFalse()
        ->and($sources['pexels']['env_key'])->toBe('PEXELS_API_KEY')
        ->and(AuditLog::where('event', 'like', 'admin.asset_source.%')->count())->toBe(3);
});

/*
| Stock search + save
*/

it('blocks stock search until the source is available', function () {
    $this->actingAs($this->owner, 'web')
        ->getJson('/api/v1/assets/stock/search?source=pexels&q=shop')
        ->assertUnprocessable()->assertJsonValidationErrors('source');
    expect($this->http)->toBeEmpty();
});

it('searches Pexels with attribution and caches results', function () {
    enableSource('pexels');

    $res = $this->actingAs($this->agent, 'web')->getJson('/api/v1/assets/stock/search?source=pexels&q=shop')->assertOk();
    expect($res->json('items.0'))->toMatchArray([
        'id' => '101', 'author_name' => 'Asha Rao', 'attribution_text' => 'Photo by Asha Rao on Pexels',
        'source_url' => 'https://www.pexels.com/photo/shop-101/',
    ])->and($res->json('items.0'))->not->toHaveKey('download_location')
        ->and($res->json('source.license_url'))->toBe('https://www.pexels.com/license/')
        ->and($this->http[0]->header('Authorization'))->toBe(['test-pexels-key']);

    $this->getJson('/api/v1/assets/stock/search?source=pexels&q=Shop')->assertOk();
    expect($this->http)->toHaveCount(1);
});

it('saves a Pexels photo by re-reading it from Pexels, with license and source', function () {
    enableSource('pexels');

    $this->actingAs($this->agent, 'web')->postJson('/api/v1/assets/stock', ['source' => 'pexels', 'id' => '101'])->assertForbidden();

    freshBrowser();
    $res = $this->actingAs($this->manager, 'web')
        ->postJson('/api/v1/assets/stock', ['source' => 'pexels', 'id' => '101', 'source_url' => 'https://evil.test', 'license_name' => 'Fake'])
        ->assertCreated();

    $asset = TenantAsset::withoutGlobalScopes()->where('ulid', $res->json('data.id'))->first();
    expect($asset)->tenant_id->toBe($this->shop->id)
        ->origin->toBe('stock')
        ->status->toBe('approved')
        ->source_url->toBe('https://www.pexels.com/photo/shop-101/')
        ->license_name->toBe('Pexels License')
        ->license_url->toBe('https://www.pexels.com/license/')
        ->author_name->toBe('Asha Rao')
        ->external_url->toBeNull()
        ->mime_type->toBe('image/png');
    Storage::disk('local')->assertExists($asset->file_path);
    expect($asset->file_path)->toStartWith("tenants/{$this->shop->id}/assets/");

    // दोबारा save → वही asset
    $this->postJson('/api/v1/assets/stock', ['source' => 'pexels', 'id' => '101'])->assertOk()->assertJsonPath('data.id', $asset->ulid);
    $this->postJson('/api/v1/assets/stock', ['source' => 'pexels', 'id' => '999'])->assertUnprocessable();
    expect(AuditLog::where('event', 'assets.stock_saved')->count())->toBe(1);
});

it('hotlinks Unsplash photos and triggers the download event', function () {
    enableSource('unsplash');

    $res = $this->actingAs($this->owner, 'web')->postJson('/api/v1/assets/stock', ['source' => 'unsplash', 'id' => 'abc123'])->assertCreated();

    expect($res->json('data'))->toMatchArray([
        'external_url' => 'https://images.unsplash.com/photo-1?ixid=K&w=1080',
        'has_file' => false,
        'attribution_text' => 'Photo by Ravi K on Unsplash',
        'author_url' => 'https://unsplash.com/@ravik?utm_source=webwhatsapp_crm&utm_medium=referral',
        'license_name' => 'Unsplash License',
    ]);
    $urls = collect($this->http)->map->url();
    expect($urls->contains(fn ($u) => str_starts_with($u, 'https://api.unsplash.com/photos/abc123/download')))->toBeTrue()
        ->and($urls->contains(fn ($u) => str_starts_with($u, 'https://images.unsplash.com')))->toBeFalse()
        ->and($this->http[0]->header('Authorization'))->toBe(['Client-ID test-unsplash-key']);
    expect(Storage::disk('local')->allFiles())->toBeEmpty();
});

/*
| Uploads — license + rights, review, isolation
*/

it('requires a license and rights confirmation for uploads and keeps them pending', function () {
    $this->actingAs($this->manager, 'web');

    $this->post('/api/v1/assets/mine', ['title' => 'Logo', 'file' => UploadedFile::fake()->image('logo.png')], ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonValidationErrors(['license_type', 'confirm_rights']);

    $this->post('/api/v1/assets/mine', [
        'title' => 'Stock pic', 'file' => UploadedFile::fake()->image('a.png'), 'license_type' => 'licensed', 'confirm_rights' => '1',
    ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors(['license_name', 'source_url']);

    // SVG नहीं (content से जाँच)
    $svg = UploadedFile::fake()->createWithContent('x.png', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
    $this->post('/api/v1/assets/mine', ['title' => 'x', 'file' => $svg, 'license_type' => 'own', 'confirm_rights' => '1'], ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonValidationErrors('file');

    $res = $this->post('/api/v1/assets/mine', [
        'title' => 'Shop front', 'file' => UploadedFile::fake()->image('front.jpg', 800, 600), 'license_type' => 'own', 'confirm_rights' => '1', 'tags' => ['store'],
    ], ['Accept' => 'application/json'])->assertCreated();

    expect($res->json('data'))->toMatchArray([
        'status' => 'pending', 'license_type' => 'own', 'license_name' => 'Own work — copyright of this workspace',
        'width' => 800, 'height' => 600, 'origin' => 'upload',
    ])->and($res->json('data.rights_confirmed_at'))->not->toBeNull();

    $id = $res->json('data.id');

    // Agent को pending नहीं दिखता; approve के बाद दिखता है
    freshBrowser();
    $this->actingAs($this->agent, 'web')->getJson('/api/v1/assets/mine')->assertOk()->assertJsonCount(0, 'data');
    $this->postJson("/api/v1/assets/mine/{$id}/approve")->assertForbidden();
    $this->get("/api/v1/assets/mine/{$id}/file")->assertNotFound();

    freshBrowser();
    $this->actingAs($this->owner, 'web')->postJson("/api/v1/assets/mine/{$id}/approve")->assertOk()->assertJsonPath('data.status', 'approved');

    freshBrowser();
    $this->actingAs($this->agent, 'web')->getJson('/api/v1/assets/mine')->assertJsonCount(1, 'data');
    $file = $this->get("/api/v1/assets/mine/{$id}/file")->assertOk();
    expect($file->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($file->headers->get('Content-Security-Policy'))->toContain('sandbox');

    freshBrowser();
    $this->actingAs($this->owner, 'web')->postJson("/api/v1/assets/mine/{$id}/disable", ['reason' => 'Copyright complaint'])
        ->assertOk()->assertJsonPath('data.status_reason', 'Copyright complaint');
    expect(AuditLog::whereIn('event', ['assets.uploaded', 'assets.approved', 'assets.disabled'])->count())->toBe(3);
});

it('keeps each workspace assets separate', function () {
    $mine = TenantAsset::create([
        'tenant_id' => $this->shop->id, 'origin' => 'upload', 'type' => 'image', 'title' => 'Secret banner', 'license_type' => 'own',
        'license_name' => 'Own work', 'status' => 'approved', 'file_path' => 'tenants/'.$this->shop->id.'/assets/a.png', 'mime_type' => 'image/png',
    ]);
    Storage::disk('local')->put($mine->file_path, pngBytes());

    $this->actingAs($this->other, 'web')->getJson('/api/v1/assets/mine')->assertOk()->assertJsonCount(0, 'data');
    $this->get("/api/v1/assets/mine/{$mine->ulid}/file")->assertNotFound();
    $this->postJson("/api/v1/assets/mine/{$mine->ulid}/disable", ['reason' => 'nope'])->assertNotFound();
    $this->deleteJson("/api/v1/assets/mine/{$mine->ulid}")->assertNotFound();
    expect($mine->fresh()->status)->toBe('approved');

    // Stock save दूसरे tenant में duplicate नहीं माना जाता
    enableSource('pexels');
    TenantAsset::create(['tenant_id' => $this->shop->id, 'origin' => 'stock', 'asset_source_id' => AssetSource::byKey('pexels')->id, 'source_asset_id' => '101', 'type' => 'image', 'title' => 'x', 'license_type' => 'stock', 'license_name' => 'Pexels License', 'status' => 'approved']);
    $this->postJson('/api/v1/assets/stock', ['source' => 'pexels', 'id' => '101'])->assertCreated();
    expect(TenantAsset::withoutGlobalScopes()->where('source_asset_id', '101')->pluck('tenant_id')->sort()->values()->all())
        ->toBe([$this->shop->id, $this->otherShop->id]);
});

/*
| Designs from templates
*/

it('saves a design only from an available template and approved images', function () {
    $template = LibraryAsset::where('source_asset_id', 'whatsapp-offer-card')->first();
    $pending = TenantAsset::create(['tenant_id' => $this->shop->id, 'origin' => 'upload', 'type' => 'image', 'title' => 'p', 'license_type' => 'own', 'license_name' => 'Own', 'status' => 'pending', 'file_path' => 'x.png']);
    $photo = TenantAsset::create(['tenant_id' => $this->shop->id, 'origin' => 'stock', 'type' => 'image', 'title' => 'Shop', 'license_type' => 'stock', 'license_name' => 'Pexels License', 'source_url' => 'https://www.pexels.com/photo/1/', 'attribution_text' => 'Photo by Asha on Pexels', 'author_name' => 'Asha', 'status' => 'approved', 'file_path' => 'y.png']);
    $otherPhoto = TenantAsset::create(['tenant_id' => $this->otherShop->id, 'origin' => 'upload', 'type' => 'image', 'title' => 'o', 'license_type' => 'own', 'license_name' => 'Own', 'status' => 'approved', 'file_path' => 'z.png']);

    $this->actingAs($this->manager, 'web');
    $post = fn (array $extra) => $this->post('/api/v1/assets/mine/designs', [
        'title' => 'Diwali offer', 'template' => $template->ulid, 'file' => UploadedFile::fake()->image('d.png', 1080, 1080), 'texts' => ['headline' => 'Big sale'], ...$extra,
    ], ['Accept' => 'application/json']);

    $post(['photo' => $pending->ulid])->assertUnprocessable()->assertJsonValidationErrors('photo');
    $post(['photo' => $otherPhoto->ulid])->assertUnprocessable()->assertJsonValidationErrors('photo');

    $res = $post(['photo' => $photo->ulid])->assertCreated();
    expect($res->json('data'))->toMatchArray([
        'type' => 'design', 'origin' => 'design', 'status' => 'approved', 'license_name' => 'Platform template license',
        'attribution_text' => 'Photo by Asha on Pexels · Shop — Pexels License',
    ])->and($res->json('data.content.components'))->toHaveCount(2)
        ->and($res->json('data.content.texts'))->toBe(['headline' => 'Big sale']);

    $template->forceFill(['status' => 'disabled'])->save();
    $post([])->assertUnprocessable()->assertJsonValidationErrors('template');
});

/*
| Platform library — admin approve / disable
*/

it('publishes admin uploads only after approval and hides disabled assets and sources', function () {
    $admin = assetAdmin();
    $this->actingAs($admin, 'web');

    $this->post('/api/v1/admin/library-assets', ['type' => 'image', 'title' => 'Office desk', 'file' => UploadedFile::fake()->image('d.jpg')], ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonValidationErrors(['source_url', 'license_name', 'license_url', 'confirm_license']);

    $id = $this->post('/api/v1/admin/library-assets', [
        'type' => 'image', 'title' => 'Office desk', 'file' => UploadedFile::fake()->image('d.jpg', 300, 200),
        'source_url' => 'https://example.org/desk', 'license_name' => 'CC0 1.0', 'license_url' => 'https://creativecommons.org/publicdomain/zero/1.0/',
        'confirm_license' => '1',
    ], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.status', 'pending')->json('data.id');

    freshBrowser();
    $this->actingAs($this->agent, 'web')->getJson('/api/v1/assets/library')->assertJsonCount(0, 'images');
    $this->get("/api/v1/assets/library/{$id}/file")->assertNotFound();

    freshBrowser();
    $this->actingAs($admin, 'web')->postJson("/api/v1/admin/library-assets/{$id}/approve")->assertOk();

    freshBrowser();
    $images = $this->actingAs($this->agent, 'web')->getJson('/api/v1/assets/library')->assertJsonCount(1, 'images')->json('images');
    expect($images[0])->toMatchArray(['license_name' => 'CC0 1.0', 'source_url' => 'https://example.org/desk']);
    $this->get("/api/v1/assets/library/{$id}/file")->assertOk();

    // Template disable → tenants को नहीं दिखता; seeded template delete नहीं होता
    $template = LibraryAsset::where('source_asset_id', 'social-tip-card')->first();
    freshBrowser();
    $this->actingAs($admin, 'web')->postJson("/api/v1/admin/library-assets/{$template->ulid}/disable", ['reason' => 'Outdated'])->assertOk();
    $this->deleteJson("/api/v1/admin/library-assets/{$template->ulid}")->assertUnprocessable();
    $this->patchJson('/api/v1/admin/asset-sources/google_fonts', ['action' => 'disable'])->assertOk();

    freshBrowser();
    $lib = $this->actingAs($this->agent, 'web')->getJson('/api/v1/assets/library')->assertOk();
    expect($lib->json('templates'))->toHaveCount(8)->and($lib->json('fonts'))->toHaveCount(0);

    freshBrowser();
    $this->actingAs($this->owner, 'web')->getJson('/api/v1/admin/library-assets')->assertForbidden();
});
