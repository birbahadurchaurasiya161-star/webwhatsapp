<?php

use App\Models\Contact;
use App\Models\ContactActivity;
use App\Models\Role;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Http\UploadedFile;

/*
|--------------------------------------------------------------------------
| Stage 3 — CSV import / export
|--------------------------------------------------------------------------
*/

function csvFile(string $content, string $name = 'contacts.csv'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, $content);
}

beforeEach(function () {
    $this->withHeaders(['Origin' => 'http://localhost:5173', 'Referer' => 'http://localhost:5173/']);
    $this->seed([PermissionSeeder::class, RoleSeeder::class]);

    [$this->owner, $this->shop] = createTenantMember('owner@shop.test', 'Shop');
    [$this->agent] = createTenantMember('agent@shop.test', 'Shop', Role::AGENT, $this->shop);
    [$this->other, $this->otherShop] = createTenantMember('owner@other.test', 'Other');
});

it('imports valid rows, reports bad ones with row numbers and logs activity', function () {
    $csv = "\xEF\xBB\xBFFull Name,Mobile Number,E-mail,Company,Address\n"
        ."Asha,98765 43210,ASHA@x.test,Acme,Pune\n"
        ."Bala,+44 7911 123456,,Globex,London\n"
        ."\n"                                              // खाली line → ignore
        ."No phone,,np@x.test,,\n"
        ."Bad email,9811111111,not-an-email,,\n"
        ."Asha again,098765-43210,,,\n";                   // file में duplicate

    $response = $this->actingAs($this->owner, 'web')
        ->post('/api/v1/contacts/import', ['file' => csvFile($csv)], ['Accept' => 'application/json'])
        ->assertOk()
        ->assertJsonPath('data.summary', ['total_rows' => 5, 'created' => 2, 'updated' => 0, 'skipped' => 1, 'failed' => 2]);

    expect($response->json('data.errors'))->toEqual([
        ['row' => 5, 'message' => 'Mobile number is missing.'],
        ['row' => 6, 'message' => 'The email field must be a valid email address.'],
        ['row' => 7, 'message' => 'Duplicate mobile in file (same as row 2).'],
    ]);

    $asha = Contact::withoutTenantScope()->where('phone', '+919876543210')->sole();
    expect($asha->tenant_id)->toBe($this->shop->id)
        ->and($asha->email)->toBe('asha@x.test')
        ->and($asha->company)->toBe('Acme')
        ->and($asha->source)->toBe('csv_import')
        ->and(Contact::withoutTenantScope()->where('phone', '+447911123456')->exists())->toBeTrue()
        ->and(ContactActivity::withoutTenantScope()->where('contact_id', $asha->id)->value('type')->value)->toBe('imported');
});

it('skips or updates existing contacts depending on duplicate_action', function () {
    $existing = Contact::factory()->create(['tenant_id' => $this->shop->id, 'phone' => '+919800000001', 'name' => 'Old', 'company' => 'Keep Co']);
    $csv = "Name,Mobile,Email,Company\nNew Name,+919800000001,new@x.test,\n";

    $this->actingAs($this->owner, 'web')
        ->post('/api/v1/contacts/import', ['file' => csvFile($csv)], ['Accept' => 'application/json'])
        ->assertJsonPath('data.summary.skipped', 1);
    expect($existing->fresh()->name)->toBe('Old');

    $this->post('/api/v1/contacts/import', ['file' => csvFile($csv), 'duplicate_action' => 'update'], ['Accept' => 'application/json'])
        ->assertJsonPath('data.summary.updated', 1);

    $existing->refresh();
    expect($existing->name)->toBe('New Name')
        ->and($existing->email)->toBe('new@x.test')
        ->and($existing->company)->toBe('Keep Co')     // खाली cell पुराना data नहीं मिटाती
        ->and(ContactActivity::withoutTenantScope()->where('contact_id', $existing->id)->value('description'))->toBe('Contact updated from CSV import');
});

it('fails rows whose email belongs to another contact and uses the chosen country code', function () {
    Contact::factory()->create(['tenant_id' => $this->shop->id, 'phone' => '+919800000001', 'email' => 'taken@x.test']);
    $csv = "name;phone;email\nA;5551234567;taken@x.test\nB;5551234568;b@x.test\n";   // semicolon CSV

    $this->actingAs($this->owner, 'web')
        ->post('/api/v1/contacts/import', ['file' => csvFile($csv), 'default_country_code' => '+1'], ['Accept' => 'application/json'])
        ->assertJsonPath('data.summary.created', 1)
        ->assertJsonPath('data.summary.failed', 1)
        ->assertJsonPath('data.errors.0.message', 'Email taken@x.test already belongs to another contact.');

    expect(Contact::withoutTenantScope()->where('phone', '+15551234568')->exists())->toBeTrue();
});

it('does not treat another tenant\'s contacts as duplicates and never writes into it', function () {
    Contact::factory()->create(['tenant_id' => $this->otherShop->id, 'phone' => '+919800000001', 'email' => 'same@x.test']);

    $this->actingAs($this->owner, 'web')
        ->post('/api/v1/contacts/import', ['file' => csvFile("Mobile,Email\n+919800000001,same@x.test\n"), 'tenant_id' => $this->otherShop->id], ['Accept' => 'application/json'])
        ->assertJsonPath('data.summary.created', 1);

    expect(Contact::withoutTenantScope()->where('phone', '+919800000001')->pluck('tenant_id')->sort()->values()->all())
        ->toBe([$this->shop->id, $this->otherShop->id]);
});

it('rejects files without a mobile column, empty files, wrong types and too many rows', function () {
    $this->actingAs($this->owner, 'web');
    $post = fn ($file) => $this->post('/api/v1/contacts/import', ['file' => $file], ['Accept' => 'application/json']);

    $post(csvFile("Name,Email\nA,a@x.test\n"))->assertUnprocessable()
        ->assertJsonPath('errors.file.0', 'The CSV must have a "Mobile" (or "Phone") column in the first row.');
    $post(csvFile("Mobile\n"))->assertUnprocessable()->assertJsonPath('errors.file.0', 'The CSV has no contact rows.');
    $post(UploadedFile::fake()->image('photo.png'))->assertUnprocessable()->assertJsonValidationErrors('file');
    $post(UploadedFile::fake()->create('big.csv', 3000, 'text/csv'))->assertUnprocessable()
        ->assertJsonPath('errors.file.0', 'The CSV file may not be larger than 2 MB.');

    $rows = "Mobile\n".implode("\n", array_map(fn ($i) => '+9198'.str_pad((string) $i, 8, '0', STR_PAD_LEFT), range(1, 5001)));
    $post(csvFile($rows))->assertUnprocessable()->assertJsonPath('errors.file.0', 'The CSV has more than 5,000 contacts. Please split it into smaller files.');
    expect(Contact::withoutTenantScope()->count())->toBe(0);
});

it('exports only this workspace\'s contacts with current filters and formula protection', function () {
    Contact::factory()->create(['tenant_id' => $this->shop->id, 'name' => '=HYPERLINK("http://evil")', 'phone' => '+919800000001', 'company' => 'Acme', 'source' => 'manual']);
    Contact::factory()->create(['tenant_id' => $this->shop->id, 'name' => 'आशा', 'phone' => '+919800000002', 'source' => 'csv_import']);
    Contact::factory()->create(['tenant_id' => $this->otherShop->id, 'name' => 'Secret', 'phone' => '+919800000003']);

    $response = $this->actingAs($this->owner, 'web')->get('/api/v1/contacts/export?sort=name', ['Accept' => 'text/csv'])->assertOk();
    $csv = $response->streamedContent();

    expect($response->headers->get('content-type'))->toContain('text/csv')
        ->and($response->headers->get('content-disposition'))->toContain('contacts-')
        ->and($csv)->toStartWith("\xEF\xBB\xBFName,Mobile,Email,Company,Address")
        ->and($csv)->toContain('"\'=HYPERLINK(""http://evil"")",+919800000001')
        ->and($csv)->toContain('आशा,+919800000002')
        ->and($csv)->not->toContain('Secret');

    $filtered = $this->get('/api/v1/contacts/export?source=csv_import')->streamedContent();
    expect($filtered)->toContain('आशा')->not->toContain('HYPERLINK');
});

it('requires import/export permissions', function () {
    $this->actingAs($this->agent, 'web');
    $this->post('/api/v1/contacts/import', ['file' => csvFile("Mobile\n+919800000001\n")], ['Accept' => 'application/json'])->assertForbidden();
    $this->getJson('/api/v1/contacts/export')->assertForbidden();
    expect(Contact::withoutTenantScope()->count())->toBe(0);
});
