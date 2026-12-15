<?php

use App\Enums\Role;
use App\Models\Barangay;
use App\Models\Building;
use App\Models\Business;
use App\Models\Lgu;
use App\Models\Parcel;
use App\Models\User;
use Database\Factories\ParcelFactory;
use Database\Seeders\RolesSeeder;
use Database\Seeders\SanJuanCitySeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/* Businesses (plan Days 66-69). */

beforeEach(function () {
    $this->seed([RolesSeeder::class, SanJuanCitySeeder::class]);
    $this->lgu = Lgu::where('psgc_code', SanJuanCitySeeder::PSGC_CODE)->sole();
    $brgy = Barangay::withoutGlobalScopes()->where('lgu_id', $this->lgu->id)->where('name', 'Greenhills')->sole();
    foreach (['encoder' => Role::Encoder, 'viewer' => Role::Viewer, 'admin' => Role::SystemAdmin, 'mapper' => Role::TaxMapper] as $key => $role) {
        $this->{$key} = User::factory()->create(['lgu_id' => $this->lgu->id]);
        $this->{$key}->setLguRole($role);
    }
    $make = fn (float $x, string $pin) => Parcel::factory()->create(['lgu_id' => $this->lgu->id, 'barangay_id' => $brgy->id, 'section' => 1, 'pin' => $pin, 'geom' => ParcelFactory::rectangle($x, 14.6)])->refresh();
    $this->a = $make(121.05, '116-02-021-01-020');
    $this->b = $make(121.06, '116-02-021-01-021');
});

/** A point inside parcel b. */
const IN_B = ['lat' => 14.6001, 'lng' => 121.0601];

it('records a business on a parcel by hand, and shows it on the map', function () {
    $building = Building::withoutGlobalScopes()->create(['lgu_id' => $this->lgu->id, 'parcel_id' => $this->a->id, 'kind' => 'commercial', 'label' => 'Shop row']);
    $biz = $this->actingAs($this->encoder)->postJson("/api/parcels/{$this->a->id}/businesses", [
        'name' => 'Aling Nena Sari-sari', 'kind' => 'retail', 'owner_name' => 'Nena Cruz', 'tin' => '123-456-789-000', 'building_id' => $building->id, 'employees' => 2,
    ])->assertCreated()->assertJsonPath('data.building', 'Shop row')->assertJsonPath('data.parcel_link', 'manual')->assertJsonPath('data.pin', '116-02-021-01-020')->json('data');

    $this->actingAs($this->viewer)->getJson("/api/parcels/{$this->a->id}/businesses")->assertOk()->assertJsonPath('data.0.name', 'Aling Nena Sari-sari');
    $this->actingAs($this->viewer)->getJson('/api/businesses/map?bbox=121.04,14.59,121.07,14.61')->assertOk()->assertJsonPath('data.0.id', $biz['id']);

    // Closed businesses leave the map; an update needs the current version.
    $this->actingAs($this->encoder)->patchJson("/api/businesses/{$biz['id']}", ['version' => $biz['version'] + 1, 'permit_status' => 'closed'])->assertStatus(409);
    $this->actingAs($this->encoder)->patchJson("/api/businesses/{$biz['id']}", ['version' => $biz['version'], 'permit_status' => 'closed'])->assertOk();
    $this->actingAs($this->viewer)->getJson('/api/businesses/map?bbox=121.04,14.59,121.07,14.61')->assertJsonCount(0, 'data');

    $this->actingAs($this->viewer)->postJson("/api/parcels/{$this->a->id}/businesses", ['name' => 'X'])->assertForbidden();
    $this->actingAs($this->encoder)->postJson("/api/parcels/{$this->a->id}/businesses", ['name' => 'Y', 'tin' => 'abc'])->assertJsonPath('errors.tin.0', 'The TIN has only digits and dashes, e.g. 123-456-789-000.');
});

/** A BPLS export as a CSV upload. */
function bplsFile(array $rows): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'bpls').'.csv';
    $h = fopen($path, 'w');
    foreach ($rows as $row) {
        fputcsv($h, $row, escape: '');
    }
    fclose($h);

    return new UploadedFile($path, 'bpls.csv', 'text/csv', null, true);
}

it('imports a BPLS export, matching parcels by PIN and position, and updates on the next import', function () {
    $header = ['Business ID', 'Business name', 'Owner', 'Line of business', 'Category', 'Address', 'Status', 'Gross sales', 'PIN', 'Latitude', 'Longitude'];
    $rows = [
        $header,
        ['BIN-001', 'Greenhills Bakery', 'Ana Reyes', 'Bakery', 'Food', '12 Ortigas Ave', 'Renewed', '1,250,000.00', '116-02-021-01-020', '', ''],
        ['BIN-002', 'Lopez Hardware', 'Jun Lopez', 'Hardware', 'retail', '3 Wilson St', 'Active', '', '', (string) IN_B['lat'], (string) IN_B['lng']],
        ['BIN-003', 'Online Shop', 'Maria Santos', 'E-commerce', '', 'Unit 5, somewhere', 'New', '', '', '', ''],
    ];

    $check = $this->actingAs($this->encoder)->post('/api/businesses/import', ['file' => bplsFile($rows)], ['Accept' => 'application/json'])->assertOk()->json('data');
    expect($check)->toMatchArray(['created' => 3, 'saved' => false, 'on_parcels' => 2, 'not_on_parcels' => 1, 'errors' => []])
        ->and($check['unlinked'][0]['name'])->toBe('Online Shop')
        ->and(Business::count())->toBe(0);

    $this->actingAs($this->encoder)->post('/api/businesses/import', ['file' => bplsFile($rows), 'save' => 1], ['Accept' => 'application/json'])
        ->assertCreated()->assertJsonPath('data.saved', true);
    $bakery = Business::where('bpls_id', 'BIN-001')->sole();
    expect($bakery->parcel_id)->toBe($this->a->id)->and($bakery->parcel_link)->toBe('pin')->and($bakery->kind)->toBe('food')
        ->and($bakery->gross_sales)->toBe(1_250_000.0)->and($bakery->source)->toBe('file')
        ->and(Business::where('bpls_id', 'BIN-002')->sole()->parcel_id)->toBe($this->b->id)
        ->and(Business::where('bpls_id', 'BIN-003')->sole()->parcel_id)->toBeNull();

    // Linking the unlinked one by hand: it stays linked on the next import, which has no PIN for it.
    $online = Business::where('bpls_id', 'BIN-003')->sole();
    $this->actingAs($this->encoder)->getJson('/api/businesses?unlinked=1&q=online')->assertJsonPath('meta.total', 1);
    $this->actingAs($this->encoder)->patchJson("/api/businesses/{$online->id}", ['version' => $online->version, 'parcel_id' => $this->b->id])->assertOk()->assertJsonPath('data.parcel_link', 'manual');

    $rows[1][6] = 'Retired';
    $again = $this->actingAs($this->encoder)->post('/api/businesses/import', ['file' => bplsFile($rows), 'save' => 1], ['Accept' => 'application/json'])->json('data');
    expect($again)->toMatchArray(['created' => 0, 'updated' => 1, 'unchanged' => 2])
        ->and(Business::count())->toBe(3)
        ->and($bakery->refresh()->permit_status)->toBe('closed')
        ->and($online->refresh()->parcel_id)->toBe($this->b->id);
});

it('saves no row of an import while any row is wrong', function () {
    $result = $this->actingAs($this->encoder)->post('/api/businesses/import', ['file' => bplsFile([
        ['BIN', 'Name', 'PIN', 'Gross sales', 'Date registered'],
        ['B1', 'Good', '116-02-021-01-020', '100', '2020-01-15'],
        ['B2', 'Bad PIN', '116-02-021-01-999', '', ''],
        ['B1', 'Again', '', 'lots', 'someday'],
        ['', 'No ID', '', '', ''],
    ]), 'save' => 1], ['Accept' => 'application/json'])->assertOk()->json('data');

    expect($result['saved'])->toBeFalse()
        ->and(array_map(fn ($e) => [$e['row'], $e['field']], $result['errors']))->toBe([
            [3, 'pin'], [4, 'gross_sales'], [4, 'registered_on'], [4, 'bpls_id'], [5, 'bpls_id'],
        ])
        ->and(Business::count())->toBe(0);
});

it('takes businesses from a BPLS system with an integration key, and the key works nowhere else', function () {
    $key = $this->actingAs($this->admin)->postJson('/api/lgu/integration-keys', ['name' => 'City BPLS'])->assertCreated()->json('data.key');
    $this->actingAs($this->encoder)->postJson('/api/lgu/integration-keys', ['name' => 'Mine'])->assertForbidden();
    $this->actingAs($this->admin)->getJson('/api/lgu/integration-keys')->assertJsonPath('data.0.name', 'City BPLS')->assertJsonMissingPath('data.0.key');
    app('auth')->forgetGuards();

    $body = ['businesses' => [
        ['bpls_id' => 'BIN-9', 'name' => 'Corner Pharmacy', 'kind' => 'retail', 'pin' => '116-02-021-01-021', 'permit_year' => 2026],
        ['bpls_id' => 'BIN-10', 'name' => 'Laundry', 'lat' => IN_B['lat'], 'lng' => IN_B['lng']],
    ]];
    $auth = ['Authorization' => "Bearer {$key}"];
    $this->postJson('/api/integrations/bpls/businesses', [...$body, 'dry_run' => true], $auth)->assertOk()->assertJsonPath('data.saved', false)->assertJsonPath('data.created', 2);
    $this->postJson('/api/integrations/bpls/businesses', $body, $auth)->assertOk()
        ->assertJsonPath('data.saved', true)->assertJsonPath('data.on_parcels', 2);
    // Sending the same again changes nothing.
    $this->postJson('/api/integrations/bpls/businesses', $body, $auth)->assertOk()->assertJsonPath('data.unchanged', 2)->assertJsonPath('data.created', 0);
    expect(Business::where('source', 'api')->count())->toBe(2);

    // Errors are reported by position in the request, with 422, and nothing is saved.
    $this->postJson('/api/integrations/bpls/businesses', ['businesses' => [['bpls_id' => 'BIN-11', 'name' => 'Ok'], ['name' => 'No id', 'lat' => 50, 'lng' => 121]]], $auth)
        ->assertStatus(422)->assertJsonPath('data.errors.0.index', 1)->assertJsonPath('data.saved', false);
    expect(Business::where('bpls_id', 'BIN-11')->exists())->toBeFalse();

    // The key opens nothing else, though it belongs to a System Admin.
    $this->getJson('/api/parcels', $auth)->assertForbidden();
    $this->getJson('/api/lgu/integration-keys', $auth)->assertForbidden();
    $this->getJson('/api/auth/me', $auth)->assertForbidden();

    // Revoked keys stop working.
    app('auth')->forgetGuards();
    $id = $this->actingAs($this->admin)->getJson('/api/lgu/integration-keys')->json('data.0.id');
    $this->actingAs($this->admin)->deleteJson("/api/lgu/integration-keys/{$id}")->assertNoContent();
    app('auth')->forgetGuards();
    $this->postJson('/api/integrations/bpls/businesses', $body, $auth)->assertUnauthorized();
});

it('refuses the sync to other tokens and roles', function () {
    $field = $this->encoder->createToken('phone', ['field'])->plainTextToken;
    $this->postJson('/api/integrations/bpls/businesses', ['businesses' => [['bpls_id' => 'X', 'name' => 'X']]], ['Authorization' => "Bearer {$field}"])->assertForbidden();
});

it('moves businesses to the new parcel they stand on after a split, and refreshes their map points', function () {
    $this->actingAs($this->admin)->postJson('/api/integrations/bpls/businesses', ['businesses' => [
        ['bpls_id' => 'W', 'name' => 'West shop', 'pin' => '116-02-021-01-020', 'lat' => 14.6001, 'lng' => 121.05001],
        ['bpls_id' => 'E', 'name' => 'East shop', 'pin' => '116-02-021-01-020', 'lat' => 14.6001, 'lng' => 121.05018],
    ]])->assertOk()->assertJsonPath('data.saved', true);
    $middle = 121.05 + 10 / (111320 * cos(deg2rad(14.6)));
    $children = $this->actingAs($this->mapper)->postJson("/api/parcels/{$this->a->id}/split", [
        'version' => $this->a->version, 'line' => ['type' => 'LineString', 'coordinates' => [[$middle, 14.5999], [$middle, 14.6004]]],
    ])->assertCreated()->json('data');

    $west = Business::where('bpls_id', 'W')->sole()->parcel_id;
    $east = Business::where('bpls_id', 'E')->sole()->parcel_id;
    expect([$west, $east])->each->toBeIn(array_column($children, 'id'))->and($west)->not->toBe($east);
    expect(DB::scalar('select count(*) from businesses where map_point is null'))->toBe(0);
});

it('keeps fields a sync leaves out, and clears fields it sends as null', function () {
    $send = fn (array $record) => $this->actingAs($this->admin)->postJson('/api/integrations/bpls/businesses', ['businesses' => [['bpls_id' => 'K', 'name' => 'Kiosk', ...$record]]])->assertOk();
    $send(['tin' => '111-222-333-000', 'owner_name' => 'Lito']);
    $send(['owner_name' => 'Lito']);
    expect(Business::where('bpls_id', 'K')->sole()->tin)->toBe('111-222-333-000');
    $send(['tin' => null]);
    expect(Business::where('bpls_id', 'K')->sole())->tin->toBeNull()->owner_name->toBe('Lito');
});
