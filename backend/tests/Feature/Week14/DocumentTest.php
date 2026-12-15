<?php

use App\Enums\Role;
use App\Models\Barangay;
use App\Models\Document;
use App\Models\Lgu;
use App\Models\Parcel;
use App\Models\User;
use Database\Factories\ParcelFactory;
use Database\Seeders\RolesSeeder;
use Database\Seeders\SanJuanCitySeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/* Parcel documents (plan Day 71). */

beforeEach(function () {
    Storage::fake('s3');
    $this->seed([RolesSeeder::class, SanJuanCitySeeder::class]);
    $this->lgu = Lgu::where('psgc_code', SanJuanCitySeeder::PSGC_CODE)->sole();
    $brgy = Barangay::withoutGlobalScopes()->where('lgu_id', $this->lgu->id)->where('name', 'Greenhills')->sole();
    foreach (['encoder' => Role::Encoder, 'viewer' => Role::Viewer, 'mapper' => Role::TaxMapper] as $key => $role) {
        $this->{$key} = User::factory()->create(['lgu_id' => $this->lgu->id]);
        $this->{$key}->setLguRole($role);
    }
    $this->parcel = Parcel::factory()->create(['lgu_id' => $this->lgu->id, 'barangay_id' => $brgy->id, 'section' => 1, 'pin' => '116-02-021-01-030', 'geom' => ParcelFactory::rectangle(121.05, 14.6)])->refresh();
});

function pdf(string $name = 'doc.pdf'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n%test\n");
}

it('keeps documents on a parcel: upload, open, describe and remove', function () {
    $doc = $this->actingAs($this->encoder)->post("/api/parcels/{$this->parcel->id}/documents", [
        'file' => pdf('TCT-12345.pdf'), 'kind' => 'title', 'title' => 'TCT No. 12345', 'reference_no' => 'T-12345', 'issued_on' => '2001-06-30',
    ], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.kind_label', 'Title (OCT/TCT/CCT)')->json('data');

    $path = Document::findOrFail($doc['id'])->path;
    Storage::disk('s3')->assertExists($path);
    $this->actingAs($this->viewer)->getJson("/api/parcels/{$this->parcel->id}/documents")->assertOk()->assertJsonPath('data.0.title', 'TCT No. 12345');
    $this->actingAs($this->viewer)->get($doc['url'])->assertOk()->assertHeader('Content-Type', 'application/pdf');

    $this->actingAs($this->viewer)->patchJson("/api/documents/{$doc['id']}", ['title' => 'X'])->assertForbidden();
    $this->actingAs($this->encoder)->patchJson("/api/documents/{$doc['id']}", ['issued_on' => '2999-01-01'])
        ->assertJsonValidationErrors(['issued_on' => 'The date issued cannot be in the future.']);
    $this->actingAs($this->encoder)->patchJson("/api/documents/{$doc['id']}", ['title' => 'TCT No. 12345 (certified copy)', 'reference_no' => ''])
        ->assertOk()->assertJsonPath('data.title', 'TCT No. 12345 (certified copy)')->assertJsonPath('data.reference_no', null);

    $this->actingAs($this->encoder)->deleteJson("/api/documents/{$doc['id']}")->assertNoContent();
    expect(Document::count())->toBe(0);
    Storage::disk('s3')->assertMissing($path);
});

it('refuses files it cannot keep, and changes to retired parcels', function () {
    $this->actingAs($this->encoder)->post("/api/parcels/{$this->parcel->id}/documents", [
        'file' => UploadedFile::fake()->create('run.exe', 10, 'application/x-msdownload'), 'kind' => 'title', 'title' => 'X',
    ], ['Accept' => 'application/json'])->assertJsonValidationErrors(['file']);
    $this->actingAs($this->encoder)->post("/api/parcels/{$this->parcel->id}/documents", [
        'file' => pdf(), 'kind' => 'passport', 'title' => '',
    ], ['Accept' => 'application/json'])->assertJsonValidationErrors(['kind', 'title']);

    $this->parcel->forceFill(['retired_at' => now()])->save();
    $this->actingAs($this->encoder)->post("/api/parcels/{$this->parcel->id}/documents", [
        'file' => pdf(), 'kind' => 'title', 'title' => 'X',
    ], ['Accept' => 'application/json'])->assertForbidden();
});

it('shows the documents of the parcel a parcel was split from', function () {
    $this->actingAs($this->encoder)->post("/api/parcels/{$this->parcel->id}/documents", [
        'file' => pdf('mother.pdf'), 'kind' => 'title', 'title' => 'Mother title',
    ], ['Accept' => 'application/json'])->assertCreated();
    $middle = 121.05 + 10 / (111320 * cos(deg2rad(14.6)));
    $children = $this->actingAs($this->mapper)->postJson("/api/parcels/{$this->parcel->id}/split", [
        'version' => $this->parcel->version, 'line' => ['type' => 'LineString', 'coordinates' => [[$middle, 14.5999], [$middle, 14.6004]]],
    ])->assertCreated()->json('data');

    $this->actingAs($this->viewer)->getJson("/api/parcels/{$children[0]['id']}/documents")
        ->assertJsonPath('data.0.title', 'Mother title')->assertJsonPath('data.0.from_pin', '116-02-021-01-030');
});
