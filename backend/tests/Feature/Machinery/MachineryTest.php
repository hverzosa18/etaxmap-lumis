<?php

use App\Enums\Role;
use App\Models\Barangay;
use App\Models\Building;
use App\Models\Lgu;
use App\Models\Machinery;
use App\Models\Parcel;
use App\Models\User;
use Database\Factories\ParcelFactory;
use Database\Seeders\RolesSeeder;
use Database\Seeders\SanJuanCitySeeder;
use Illuminate\Http\UploadedFile;
use OwenIt\Auditing\Models\Audit;

/* Machinery on parcels (plan Days 61-64). */

beforeEach(function () {
    config(['audit.console' => true]);
    $this->seed([RolesSeeder::class, SanJuanCitySeeder::class]);
    $this->lgu = Lgu::where('psgc_code', SanJuanCitySeeder::PSGC_CODE)->sole();
    $brgy = Barangay::withoutGlobalScopes()->where('lgu_id', $this->lgu->id)->where('name', 'Greenhills')->sole();
    foreach (['encoder' => Role::Encoder, 'viewer' => Role::Viewer, 'mapper' => Role::TaxMapper, 'admin' => Role::SystemAdmin] as $key => $role) {
        $this->{$key} = User::factory()->create(['lgu_id' => $this->lgu->id]);
        $this->{$key}->setLguRole($role);
    }
    $this->parcel = Parcel::factory()->create(['lgu_id' => $this->lgu->id, 'barangay_id' => $brgy->id, 'section' => 1,
        'pin' => '116-02-021-01-020', 'geom' => ParcelFactory::rectangle(121.05, 14.6)])->refresh();
    $this->building = Building::withoutGlobalScopes()->create(['lgu_id' => $this->lgu->id, 'parcel_id' => $this->parcel->id, 'kind' => 'industrial', 'label' => 'Plant 1']);
});

function generator(array $extra = []): array
{
    return ['name' => 'Diesel generator', 'kind' => 'power', 'brand' => 'Cummins', 'capacity' => '500 kVA', 'date_acquired' => '2017-01-10',
        'date_operated' => '2018-03-01', 'acquisition_cost' => 1_000_000, 'freight_cost' => 50_000, 'installation_cost' => 150_000, ...$extra];
}

it('records machinery and values it at its depreciated cost', function () {
    $this->travelTo(now()->setDate(2026, 3, 1));
    $m = $this->actingAs($this->encoder)->postJson("/api/parcels/{$this->parcel->id}/machinery", generator(['building_id' => $this->building->id]))
        ->assertCreated()
        ->assertJsonPath('data.building', 'Plant 1')
        ->assertJsonPath('data.valuation.original_cost', 1_200_000)
        ->assertJsonPath('data.valuation.years_used', 8)
        ->assertJsonPath('data.valuation.value', 720_000)
        ->assertJsonPath('data.status', 'in_use')
        ->json('data');
    expect($m['schedule'])->toHaveCount(17);

    $this->actingAs($this->viewer)->getJson("/api/parcels/{$this->parcel->id}/machinery")->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.schedule', null)->assertJsonPath('depreciation.from_code', true);

    // The LGU's slower rate applies once set.
    $this->lgu->update(['config' => [...(array) $this->lgu->config, 'machinery' => ['depreciation_percent_per_year' => 4, 'minimum_residual_percent' => null]]]);
    $this->actingAs($this->viewer)->getJson("/api/machinery/{$m['id']}")->assertJsonPath('data.valuation.value', 816_000);
});

it('updates with a version check and audit, and deletes', function () {
    $m = $this->actingAs($this->encoder)->postJson("/api/parcels/{$this->parcel->id}/machinery", generator())->json('data');
    $this->actingAs($this->encoder)->patchJson("/api/machinery/{$m['id']}", ['version' => $m['version'] + 1, 'status' => 'idle'])->assertStatus(409);
    $this->actingAs($this->encoder)->patchJson("/api/machinery/{$m['id']}", ['version' => $m['version'], 'status' => 'idle', 'freight_cost' => null])
        ->assertOk()->assertJsonPath('data.status', 'idle')->assertJsonPath('data.freight_cost', 0)->assertJsonPath('data.version', $m['version'] + 1);
    expect(Audit::where('auditable_type', Machinery::class)->where('event', 'updated')->sole()->new_values)->toMatchArray(['status' => 'idle']);
    $this->actingAs($this->encoder)->deleteJson("/api/machinery/{$m['id']}")->assertNoContent();
    expect(Machinery::count())->toBe(0);
});

it('checks the fields', function () {
    $url = "/api/parcels/{$this->parcel->id}/machinery";
    $this->actingAs($this->encoder)->postJson($url, ['kind' => 'spaceship'])->assertJsonValidationErrors(['name', 'kind', 'acquisition_cost']);
    $this->actingAs($this->encoder)->postJson($url, generator(['date_operated' => '2016-01-01']))
        ->assertJsonPath('errors.date_operated.0', 'The machine cannot have run before it was acquired.');
    $this->actingAs($this->encoder)->postJson($url, generator(['date_acquired' => now()->addYear()->toDateString(), 'date_operated' => null]))
        ->assertJsonPath('errors.date_acquired.0', 'The date acquired cannot be in the future.');
    $other = Parcel::factory()->create(['lgu_id' => $this->lgu->id, 'barangay_id' => $this->parcel->barangay_id, 'geom' => ParcelFactory::rectangle(121.06, 14.6)]);
    $elsewhere = Building::withoutGlobalScopes()->create(['lgu_id' => $this->lgu->id, 'parcel_id' => $other->id, 'kind' => 'industrial']);
    $this->actingAs($this->encoder)->postJson($url, generator(['building_id' => $elsewhere->id]))->assertJsonPath('errors.building_id.0', 'Choose a building on this parcel.');
});

it('keeps machinery changes to editors and active parcels', function () {
    $this->actingAs($this->viewer)->postJson("/api/parcels/{$this->parcel->id}/machinery", generator())->assertForbidden();
    $this->actingAs($this->admin)->postJson("/api/parcels/{$this->parcel->id}/machinery", generator())->assertForbidden();
    $this->parcel->forceFill(['retired_at' => now()])->save();
    $this->actingAs($this->encoder)->postJson("/api/parcels/{$this->parcel->id}/machinery", generator())->assertForbidden();
});

it('moves machinery with its building through a split, and keeps a draft with machinery from deletion', function () {
    $dx = 1 / (111320 * cos(deg2rad(14.6)));
    // The building stands in the east half; the second machine is in no building.
    DB::update('update buildings set geom = ST_Multi(ST_MakeEnvelope(?, 14.60001, ?, 14.60005, 4326)) where id = ?', [121.05 + 14 * $dx, 121.05 + 18 * $dx, $this->building->id]);
    $this->actingAs($this->encoder)->postJson("/api/parcels/{$this->parcel->id}/machinery", generator(['building_id' => $this->building->id]))->assertCreated();
    $this->actingAs($this->encoder)->postJson("/api/parcels/{$this->parcel->id}/machinery", generator(['name' => 'Water pump', 'kind' => 'pumping']))->assertCreated();

    $middle = 121.05 + 10 * $dx;
    $children = $this->actingAs($this->mapper)->postJson("/api/parcels/{$this->parcel->id}/split", [
        'version' => $this->parcel->version, 'line' => ['type' => 'LineString', 'coordinates' => [[$middle, 14.5999], [$middle, 14.6004]]],
    ])->assertCreated()->json('data');
    $ids = array_column($children, 'id');

    $inBuilding = Machinery::where('name', 'Diesel generator')->sole();
    expect($inBuilding->parcel_id)->toBe(Building::find($this->building->id)->parcel_id)
        ->and(Machinery::where('name', 'Water pump')->sole()->parcel_id)->toBe($ids[0]);
    $this->actingAs($this->mapper)->deleteJson("/api/parcels/{$ids[0]}")->assertUnprocessable();
});

/** A spreadsheet of rows under a header row, as a CSV upload. */
function sheet(array $rows): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'mach').'.csv';
    $h = fopen($path, 'w');
    foreach ($rows as $row) {
        fputcsv($h, $row, escape: '');
    }
    fclose($h);

    return new UploadedFile($path, 'machinery.csv', 'text/csv', null, true);
}

it('imports machinery from a spreadsheet after checking every row', function () {
    $header = ['PIN', 'Building', 'Name', 'Type', 'Brand', 'Date acquired', 'Date first operated', 'Acquisition cost', 'Freight', 'Status', 'Color'];
    $good = ['116-02-021-01-020', 'plant 1', 'Boiler', 'Heating and cooling', 'Babcock', '2019-05-31', '06/15/2019', '₱2,500,000.00', '25,000', 'In use', 'blue'];

    // Checking only: nothing saved.
    $check = $this->actingAs($this->encoder)->post('/api/machinery/import', ['file' => sheet([$header, $good])], ['Accept' => 'application/json'])
        ->assertOk()->json('data');
    expect($check)->toMatchArray(['rows' => 1, 'saved' => 0, 'errors' => [], 'unknown_columns' => ['Color']])
        ->and($check['preview'][0])->toMatchArray(['pin' => '116-02-021-01-020', 'kind' => 'heating_cooling', 'acquisition_cost' => 2_500_000.0])
        ->and(Machinery::count())->toBe(0);

    // A wrong row stops them all.
    $bad = ['116-02-021-01-999', '', 'Press', 'production', '', 'last year', '', 'cheap', '', '', ''];
    $result = $this->actingAs($this->encoder)->post('/api/machinery/import', ['file' => sheet([$header, $good, $bad]), 'save' => 1], ['Accept' => 'application/json'])
        ->assertOk()->json('data');
    expect($result['saved'])->toBe(0)
        ->and(array_column($result['errors'], 'field'))->toBe(['pin', 'acquisition_cost', 'date_acquired'])
        ->and(array_unique(array_column($result['errors'], 'row')))->toBe([3])
        ->and(Machinery::count())->toBe(0);

    $this->actingAs($this->encoder)->post('/api/machinery/import', ['file' => sheet([$header, $good, ['', '', '', '', '', '', '', '', '', '', '']]), 'save' => 1], ['Accept' => 'application/json'])
        ->assertCreated()->assertJsonPath('data.saved', 1);
    $m = Machinery::sole();
    expect($m->building_id)->toBe($this->building->id)
        ->and($m->date_operated?->toDateString())->toBe('2019-06-15')
        ->and($m->originalCost())->toBe(2_525_000.0);
});

it('explains files it cannot use', function () {
    $this->actingAs($this->encoder)->post('/api/machinery/import', ['file' => sheet([['Name', 'Cost']])], ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonPath('message', 'The file has no rows under its header row.');
    $this->actingAs($this->encoder)->post('/api/machinery/import', ['file' => sheet([['Name', 'Acquisition cost'], ['Boiler', '1']])], ['Accept' => 'application/json'])
        ->assertJsonPath('message', 'The file has no pin column. Use the template, or name the columns as it does.');
    $this->actingAs($this->viewer)->post('/api/machinery/import', ['file' => sheet([['PIN'], ['x']])], ['Accept' => 'application/json'])->assertForbidden();
});
