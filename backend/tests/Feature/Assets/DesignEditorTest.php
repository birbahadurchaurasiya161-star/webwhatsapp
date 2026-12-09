<?php

use App\Models\AuditLog;
use App\Models\Design;
use App\Models\LibraryAsset;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantAsset;
use Database\Seeders\AssetLibrarySeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/*
|--------------------------------------------------------------------------
| Image Template Editor (Step 33) — /api/v1/designs
|--------------------------------------------------------------------------
*/

function designDoc(array $elements = [], array $extra = []): array
{
    return [
        'width' => 1080, 'height' => 1080,
        'background' => ['type' => 'color', 'color' => '#FFFFFF'],
        'elements' => $elements,
        ...$extra,
    ];
}

function textEl(string $id = 't1', array $extra = []): array
{
    return ['id' => $id, 'type' => 'text', 'x' => 80, 'y' => 100, 'w' => 900, 'text' => 'Big Sale', 'font' => 'Poppins', 'size' => 72, 'weight' => 700, 'color' => '#111827', 'align' => 'center', ...$extra];
}

function shopImage(Tenant $tenant, string $status = 'approved', array $extra = []): TenantAsset
{
    return TenantAsset::create([
        'tenant_id' => $tenant->id, 'origin' => 'stock', 'type' => 'image', 'title' => 'Shop photo', 'license_type' => 'stock',
        'license_name' => 'Pexels License', 'attribution_text' => 'Photo by Asha on Pexels', 'source_url' => 'https://www.pexels.com/photo/1/',
        'status' => $status, 'file_path' => 'tenants/'.$tenant->id.'/assets/x.png', 'mime_type' => 'image/png', ...$extra,
    ]);
}

beforeEach(function () {
    $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);
    $this->seed([PermissionSeeder::class, RoleSeeder::class, AssetLibrarySeeder::class]);
    Storage::fake('local');

    [$this->owner, $this->shop] = createTenantMember('owner@shop.test', 'Shop');
    [$this->manager] = createTenantMember('manager@shop.test', 'Shop', Role::MANAGER, $this->shop);
    [$this->agent] = createTenantMember('agent@shop.test', 'Shop', Role::AGENT, $this->shop);
    [$this->other, $this->otherShop] = createTenantMember('owner@other.test', 'Other');
});

it('creates a design from a template and normalises the document', function () {
    $template = LibraryAsset::where('source_asset_id', 'whatsapp-offer-card')->first();
    $photo = shopImage($this->shop);

    $res = $this->actingAs($this->manager, 'web')->postJson('/api/v1/designs', [
        'name' => 'Diwali offer',
        'template' => $template->ulid,
        'document' => designDoc([
            textEl('t1', ['unknown' => 'dropped', 'x' => '80.456']),
            ['id' => 'img1', 'type' => 'image', 'x' => 540, 'y' => 0, 'w' => 540, 'h' => 1080, 'asset' => $photo->ulid],
            ['id' => 'logo', 'type' => 'image', 'x' => 40, 'y' => 40, 'w' => 160, 'h' => 80, 'asset' => null, 'role' => 'logo', 'fit' => 'contain'],
            ['id' => 'r1', 'type' => 'rect', 'x' => 0, 'y' => 0, 'w' => 540, 'h' => 1080, 'color' => '#065F46'],
        ], ['background' => ['type' => 'gradient', 'color' => '#000000', 'from' => '#111111', 'to' => '#222222']]),
    ])->assertCreated();

    $doc = $res->json('data.document');
    expect($res->json('data'))->toMatchArray(['name' => 'Diwali offer', 'width' => 1080, 'height' => 1080, 'version' => 1])
        ->and($res->json('data.template.title'))->toBe('WhatsApp offer card')
        ->and($doc['elements'][0])->not->toHaveKey('unknown')
        ->and($doc['elements'][0]['x'])->toBe(80.46)
        ->and($doc['elements'][0]['line_height'])->toBe(1.2)
        ->and($doc['elements'][1])->toMatchArray(['asset' => $photo->ulid, 'fit' => 'cover', 'role' => 'photo'])
        ->and($doc['elements'][3]['color'])->toBe('#065f46')
        ->and($doc['background']['from'])->toBe('#111111')
        ->and($res->json('data.assets.0'))->toMatchArray(['id' => $photo->ulid, 'usable' => true, 'attribution_text' => 'Photo by Asha on Pexels']);

    expect(AuditLog::where('event', 'designs.created')->count())->toBe(1);
});

it('rejects invalid documents, unknown fonts and images that are not usable', function () {
    $this->actingAs($this->owner, 'web');
    $post = fn (array $doc) => $this->postJson('/api/v1/designs', ['name' => 'X', 'document' => $doc]);

    $post(designDoc([], ['width' => 50]))->assertUnprocessable()->assertJsonValidationErrors('width');
    $post(designDoc([textEl('t1', ['font' => 'Comic Sans MS'])]))->assertUnprocessable()->assertJsonValidationErrors('elements.0.font');
    $post(designDoc([textEl('t1', ['color' => 'red'])]))->assertUnprocessable()->assertJsonValidationErrors('elements.0.color');
    $post(designDoc([textEl('a'), textEl('a')]))->assertUnprocessable()->assertJsonValidationErrors('elements.0.id');
    $post(designDoc([['id' => 'x', 'type' => 'script', 'x' => 0, 'y' => 0, 'w' => 10, 'h' => 10]]))->assertUnprocessable();
    $post(designDoc(array_map(fn ($i) => textEl("t{$i}"), range(1, 81))))->assertUnprocessable()->assertJsonValidationErrors('elements');

    // Pending image / दूसरे workspace का image → नहीं
    $pending = shopImage($this->shop, 'pending');
    $foreign = shopImage($this->otherShop);
    $img = fn (string $ulid) => ['id' => 'i', 'type' => 'image', 'x' => 0, 'y' => 0, 'w' => 10, 'h' => 10, 'asset' => $ulid];
    $post(designDoc([$img($pending->ulid)]))->assertUnprocessable()->assertJsonValidationErrors('document');
    $post(designDoc([$img($foreign->ulid)]))->assertUnprocessable()->assertJsonValidationErrors('document');
    $post(designDoc([], ['background' => ['type' => 'color', 'color' => '#ffffff', 'image' => $foreign->ulid]]))->assertUnprocessable();

    expect(Design::withoutGlobalScopes()->count())->toBe(0);
});

it('saves with a thumbnail, bumps the version and blocks stale saves', function () {
    $this->actingAs($this->owner, 'web');
    $id = $this->postJson('/api/v1/designs', ['name' => 'Post', 'document' => designDoc([textEl()])])->assertCreated()->json('data.id');

    $save = fn (int $version, array $doc, ?UploadedFile $thumb = null) => $this->post("/api/v1/designs/{$id}", array_filter([
        'name' => 'Post v2', 'version' => $version, 'document' => json_encode($doc), 'thumbnail' => $thumb,
    ]), ['Accept' => 'application/json']);

    $res = $save(1, designDoc([textEl('t1', ['text' => 'New text'])], ['width' => 1200, 'height' => 628]), UploadedFile::fake()->image('t.jpg', 300, 157))->assertOk();
    expect($res->json('data'))->toMatchArray(['name' => 'Post v2', 'width' => 1200, 'height' => 628, 'version' => 2, 'has_thumbnail' => true])
        ->and($res->json('data.document.elements.0.text'))->toBe('New text');

    $design = Design::withoutGlobalScopes()->where('ulid', $id)->first();
    Storage::disk('local')->assertExists($design->thumbnail_path);
    expect($design->thumbnail_path)->toStartWith("tenants/{$this->shop->id}/assets/designs/");
    $this->get("/api/v1/designs/{$id}/thumbnail")->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');

    // पुराना version → 409, कुछ नहीं बदलता
    $save(1, designDoc([textEl('t1', ['text' => 'Stale'])]))->assertStatus(409)->assertJsonPath('version', 2);
    expect($design->fresh()->document['elements'][0]['text'])->toBe('New text');

    // Thumbnail बदलने पर पुरानी फ़ाइल हटती है
    $old = $design->thumbnail_path;
    $save(2, designDoc([textEl()]), UploadedFile::fake()->image('t2.jpg', 300, 300))->assertOk();
    Storage::disk('local')->assertMissing($old);
});

it('lets agents view but not edit, and keeps designs inside the workspace', function () {
    $design = Design::create(['tenant_id' => $this->shop->id, 'name' => 'Secret', 'width' => 1080, 'height' => 1080, 'document' => designDoc([textEl()]), 'created_by' => $this->owner->id]);

    $this->actingAs($this->agent, 'web')->getJson('/api/v1/designs')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('can.create', false);
    $this->getJson("/api/v1/designs/{$design->ulid}")->assertOk();
    $this->postJson('/api/v1/designs', ['name' => 'X', 'document' => designDoc()])->assertForbidden();
    $this->post("/api/v1/designs/{$design->ulid}", ['name' => 'X', 'version' => 1, 'document' => json_encode(designDoc())], ['Accept' => 'application/json'])->assertForbidden();
    $this->deleteJson("/api/v1/designs/{$design->ulid}")->assertForbidden();

    freshBrowser();
    $this->actingAs($this->other, 'web')->getJson('/api/v1/designs')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson("/api/v1/designs/{$design->ulid}")->assertNotFound();
    $this->post("/api/v1/designs/{$design->ulid}", ['name' => 'Hacked', 'version' => 1, 'document' => json_encode(designDoc())], ['Accept' => 'application/json'])->assertNotFound();
    $this->postJson("/api/v1/designs/{$design->ulid}/duplicate")->assertNotFound();
    $this->deleteJson("/api/v1/designs/{$design->ulid}")->assertNotFound();
    expect($design->fresh()->name)->toBe('Secret');
});

it('duplicates, deletes by creator or manager, and lists fonts', function () {
    $this->actingAs($this->manager, 'web');
    $id = $this->postJson('/api/v1/designs', ['name' => 'Banner', 'document' => designDoc([textEl()])])->json('data.id');

    $copy = $this->postJson("/api/v1/designs/{$id}/duplicate")->assertCreated()->assertJsonPath('data.name', 'Copy of Banner')->json('data.id');
    expect(Design::withoutGlobalScopes()->where('ulid', $copy)->first()->document)->toBe(Design::withoutGlobalScopes()->where('ulid', $id)->first()->document);

    $fonts = $this->getJson('/api/v1/designs/fonts')->assertOk()->json('data');
    expect(collect($fonts)->pluck('family'))->toContain('Poppins', 'Noto Sans Devanagari')
        ->and($fonts[0]['license_name'])->toBe('SIL Open Font License 1.1');

    // Owner की बनाई design — manager (assets.manage) delete कर सकता है
    freshBrowser();
    $ownerDesign = $this->actingAs($this->owner, 'web')->postJson('/api/v1/designs', ['name' => 'Owner', 'document' => designDoc()])->json('data.id');
    freshBrowser();
    $this->actingAs($this->manager, 'web')->deleteJson("/api/v1/designs/{$ownerDesign}")->assertOk();
    $this->deleteJson("/api/v1/designs/{$id}")->assertOk();
    expect(Design::withoutGlobalScopes()->pluck('ulid')->all())->toBe([$copy])
        ->and(AuditLog::where('event', 'designs.deleted')->count())->toBe(2);
});

it('exports a design to My assets with the credits of the images used', function () {
    $template = LibraryAsset::where('source_asset_id', 'social-product-spotlight')->first();
    $photo = shopImage($this->shop);
    $this->actingAs($this->owner, 'web');
    $id = $this->postJson('/api/v1/designs', ['name' => 'Spotlight', 'template' => $template->ulid, 'document' => designDoc([
        ['id' => 'p', 'type' => 'image', 'x' => 0, 'y' => 0, 'w' => 500, 'h' => 500, 'asset' => $photo->ulid],
    ])])->json('data.id');

    $asset = $this->post("/api/v1/designs/{$id}/assets", ['file' => UploadedFile::fake()->image('out.png', 1080, 1080)], ['Accept' => 'application/json'])
        ->assertCreated()->json('data.id');

    $saved = TenantAsset::where('ulid', $asset)->first();
    expect($saved)->origin->toBe('design')->status->toBe('approved')
        ->license_name->toBe('Platform template license')
        ->attribution_text->toBe('Photo by Asha on Pexels')
        ->and($saved->content['components'][0]['license'])->toBe('Pexels License')
        ->and($saved->content['design'])->toBe($id);

    // Image बाद में disable हुआ → design खुलता है पर "usable: false", और उसके साथ save नहीं होता
    $photo->forceFill(['status' => 'disabled'])->save();
    $this->getJson("/api/v1/designs/{$id}")->assertOk()->assertJsonPath('data.assets.0.usable', false);
    $this->post("/api/v1/designs/{$id}", ['name' => 'S', 'version' => 1, 'document' => json_encode(designDoc([
        ['id' => 'p', 'type' => 'image', 'x' => 0, 'y' => 0, 'w' => 500, 'h' => 500, 'asset' => $photo->ulid],
    ]))], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('document');
});
