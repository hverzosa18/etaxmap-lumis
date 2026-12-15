<?php

use App\Console\Commands\RolesMatrix;
use App\Enums\Role;
use App\Models\Barangay;
use App\Models\Building;
use App\Models\Business;
use App\Models\Lgu;
use App\Models\Owner;
use App\Models\Parcel;
use App\Models\User;
use Database\Factories\ParcelFactory;
use Database\Seeders\RolesSeeder;
use Database\Seeders\SanJuanCitySeeder;
use Illuminate\Support\Facades\Cache;

/* Global search, the dashboard, the role review and the inventory report (plan Days 72-75). */

beforeEach(function () {
    config(['audit.console' => true]); // tests run from the console, where auditing is off
    $this->seed([RolesSeeder::class, SanJuanCitySeeder::class]);
    $this->lgu = Lgu::where('psgc_code', SanJuanCitySeeder::PSGC_CODE)->sole();
    $this->brgy = Barangay::withoutGlobalScopes()->where('lgu_id', $this->lgu->id)->where('name', 'Greenhills')->sole();
    foreach (['viewer' => Role::Viewer, 'assessor' => Role::Assessor, 'field' => Role::FieldStaff] as $key => $role) {
        $this->{$key} = User::factory()->create(['lgu_id' => $this->lgu->id]);
        $this->{$key}->setLguRole($role);
    }
    $lgu = ['lgu_id' => $this->lgu->id];
    $owner = Owner::withoutGlobalScopes()->create([...$lgu, 'name' => 'Maria Dela Cruz', 'tin' => '123456789']);
    Owner::withoutGlobalScopes()->create([...$lgu, 'name' => 'Maria Dela Cruzz']);
    $make = fn (float $x, ?string $pin, array $more = []) => Parcel::factory()->create([
        'lgu_id' => $this->lgu->id, 'barangay_id' => $this->brgy->id, 'section' => 1, 'pin' => $pin, 'geom' => ParcelFactory::rectangle($x, 14.6), ...$more,
    ])->refresh();
    $this->a = $make(121.05, '116-02-021-01-040', ['owner_id' => $owner->id, 'classification' => 'R', 'titled_area_sqm' => 100]);
    $this->b = $make(121.06, null, ['classification' => 'C', 'lot_no' => 'Lot 7-B']);
    // Overlaps a by half.
    $this->c = $make(121.05 + 10 / (111320 * cos(deg2rad(14.6))), '116-02-021-01-041', ['classification' => null, 'titled_area_sqm' => null]);
    Building::withoutGlobalScopes()->create([...$lgu, 'parcel_id' => $this->a->id, 'kind' => 'commercial', 'label' => 'Cruz Warehouse']);
    Business::withoutGlobalScopes()->create([...$lgu, 'name' => 'Cruz Bakery', 'kind' => 'food', 'parcel_id' => $this->a->id, 'bpls_id' => 'BIN-77', 'source' => 'manual']);
    // Something in the audit log for the dashboard's recent activity.
    $this->actingAs($this->assessor)->patchJson("/api/parcels/{$this->b->id}", ['version' => $this->b->version, 'remarks' => 'Checked'])->assertOk();
    app('auth')->forgetGuards();
});

it('finds parcels, owners, buildings and businesses in one search, despite a typo', function () {
    $found = $this->actingAs($this->viewer)->getJson('/api/search?q=cruz')->assertOk()->json('data');
    expect(array_column($found['owners']['items'], 'name'))->toContain('Maria Dela Cruz', 'Maria Dela Cruzz')
        ->and($found['parcels']['items'][0]['pin'])->toBe('116-02-021-01-040')
        ->and($found['buildings']['items'][0]['label'])->toBe('Cruz Warehouse')
        ->and($found['businesses']['items'][0]['name'])->toBe('Cruz Bakery');

    $this->actingAs($this->viewer)->getJson('/api/search?q='.urlencode('maria dela crus'))->assertJsonPath('data.owners.items.0.name', 'Maria Dela Cruz');
    // A PIN without dashes, a TIN with them, a lot number, a BPLS ID.
    $this->actingAs($this->viewer)->getJson('/api/search?q=1160202101040')->assertJsonPath('data.parcels.items.0.id', $this->a->id);
    $this->actingAs($this->viewer)->getJson('/api/search?q=123-456')->assertJsonPath('data.owners.items.0.tin', '123456789');
    $this->actingAs($this->viewer)->getJson('/api/search?q='.urlencode('lot 7'))->assertJsonPath('data.parcels.items.0.id', $this->b->id);
    $this->actingAs($this->viewer)->getJson('/api/search?q=bin-77')->assertJsonPath('data.businesses.items.0.name', 'Cruz Bakery');
    $this->actingAs($this->viewer)->getJson('/api/search?q=x')->assertJsonValidationErrors(['q']);
});

it('never finds another LGU\'s records', function () {
    $other = Lgu::create(['name' => 'Municipality of Testville', 'type' => 'Municipality', 'region' => 'Region IV-A', 'psgc_code' => '0405899000']);
    $stranger = User::factory()->create(['lgu_id' => $other->id]);
    $stranger->setLguRole(Role::Viewer);
    $found = $this->actingAs($stranger)->getJson('/api/search?q=cruz')->assertOk()->json('data');
    expect($found['owners']['count'] + $found['parcels']['count'] + $found['buildings']['count'] + $found['businesses']['count'])->toBe(0);
});

it('fills the dashboard with counts, quality checks and recent activity', function () {
    Cache::flush();
    $data = $this->actingAs($this->assessor)->getJson('/api/dashboard')->assertOk()->json('data');
    expect($data['parcels'])->toMatchArray(['active' => 3, 'mapped' => 3, 'without_pin' => 1])
        ->and($data['businesses'])->toMatchArray(['open' => 1, 'linked' => 1])
        ->and($data['quality'])->toMatchArray(['overlaps' => 1, 'duplicate_owners' => 2, 'area_mismatch' => 1])
        ->and($data['activity'][0])->toMatchArray(['what' => 'Changed parcel #'.$this->b->id, 'who' => $this->assessor->name, 'parcel_id' => $this->b->id]);
    // Only those who may read the audit log see who changed what.
    $this->actingAs($this->viewer)->getJson('/api/dashboard')->assertJsonPath('data.activity', null);

    $row = collect($this->actingAs($this->viewer)->getJson('/api/barangays')->assertOk()->json('data'))->firstWhere('name', 'Greenhills');
    expect($row)->toMatchArray(['parcels' => 3, 'parcels_without_pin' => 1, 'parcels_without_geometry' => 0, 'buildings' => 1, 'businesses' => 1]);
});

it('reports the parcel inventory by barangay and classification, and exports it to Excel', function () {
    $report = $this->actingAs($this->viewer)->getJson('/api/reports/inventory')->assertOk()->json('data');
    $row = collect($report['rows'])->firstWhere('name', 'Greenhills');
    expect($row['by_class'])->toMatchArray(['R' => 1, 'C' => 1, 'none' => 1])
        ->and($row)->toMatchArray(['parcels' => 3, 'mapped' => 3, 'with_pin' => 2, 'buildings' => 1, 'businesses' => 1])
        ->and($row['mapped_area_sqm'])->toBeGreaterThan(1000)
        ->and($report['totals']['parcels'])->toBe(3)
        ->and(end($report['classes'])['name'])->toBe('Unclassified');

    $response = $this->actingAs($this->viewer)->get('/api/reports/inventory/export')->assertOk()
        ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    expect($response->headers->get('Content-Disposition'))->toContain('parcel-inventory-');
    $zip = new ZipArchive;
    expect($zip->open($response->baseResponse->getFile()->getPathname()))->toBeTrue();
    expect((string) $zip->getFromName('xl/sharedStrings.xml'))->toContain('Greenhills', 'Total parcels', 'Unclassified', 'Total');

    $this->actingAs($this->field)->getJson('/api/reports/inventory')->assertForbidden();
});

it('describes every role and what it may do', function () {
    $roles = $this->actingAs($this->viewer)->getJson('/api/roles')->assertOk()->json('data');
    expect($roles['roles'])->toHaveCount(count(Role::cases()))
        ->and(collect($roles['permissions'])->firstWhere('value', 'documents.manage')['roles'])->toBe(['assessor', 'appraiser', 'tax_mapper', 'encoder'])
        ->and(RolesMatrix::markdown())->toContain('| Add and remove parcel documents |  | ✓ | ✓ | ✓ | ✓ |');
});
