<?php

use App\Domain\Gis\ParcelTiles;
use App\Enums\Role;
use App\Models\Barangay;
use App\Models\Lgu;
use App\Models\Parcel;
use App\Models\User;
use App\Support\Tenancy\RowLevelSecurity;
use Database\Factories\ParcelFactory;
use Database\Seeders\RolesSeeder;
use Database\Seeders\SanJuanCitySeeder;

/* Parcel vector tiles (plan Day 49). */

beforeEach(function () {
    $this->seed([RolesSeeder::class, SanJuanCitySeeder::class]);
    $this->lgu = Lgu::where('psgc_code', SanJuanCitySeeder::PSGC_CODE)->sole();
    $this->barangay = Barangay::withoutGlobalScopes()->where('lgu_id', $this->lgu->id)->firstOrFail();
    foreach (['mapper' => Role::TaxMapper, 'assessor' => Role::Assessor] as $key => $role) {
        $this->{$key} = User::factory()->create(['lgu_id' => $this->lgu->id]);
        $this->{$key}->setLguRole($role);
    }
    $this->parcel = Parcel::factory()->create(['lgu_id' => $this->lgu->id, 'barangay_id' => $this->barangay->id, 'pin' => '116-02-021-01-001',
        'tax_status' => 'paid', 'geom' => ParcelFactory::rectangle(121.0400, 14.6000, 60, 60)]);
});

afterEach(fn () => RowLevelSecurity::reset());

/** The XYZ tile holding a point. */
function tileAt(float $lng, float $lat, int $z): array
{
    $n = 2 ** $z;
    $r = deg2rad($lat);

    return [$z, (int) floor(($lng + 180) / 360 * $n), (int) floor((1 - log(tan($r) + 1 / cos($r)) / M_PI) / 2 * $n)];
}

it('serves parcels as Mapbox vector tiles, with tax status only for those who may see it', function () {
    [$z, $x, $y] = tileAt(121.0401, 14.6001, 16);
    $plain = $this->actingAs($this->mapper)->get("/api/tiles/parcels/{$z}/{$x}/{$y}.mvt")->assertOk();
    expect($plain->headers->get('content-type'))->toBe('application/vnd.mapbox-vector-tile')
        ->and(strlen($plain->getContent()))->toBeGreaterThan(20)
        ->and($plain->getContent())->toContain('parcels')->toContain('assessment_status')->not->toContain('tax_status');

    $taxed = $this->actingAs($this->assessor)->get("/api/tiles/parcels/{$z}/{$x}/{$y}.mvt")->assertOk();
    expect($taxed->getContent())->toContain('tax_status')->toContain('paid');

    // An empty part of the map, and zoom levels out of range.
    [$z, $x, $y] = tileAt(121.2, 14.8, 16);
    expect($this->actingAs($this->mapper)->get("/api/tiles/parcels/{$z}/{$x}/{$y}.mvt")->assertOk()->getContent())->toBe('');
    $this->actingAs($this->mapper)->get('/api/tiles/parcels/5/1/1.mvt')->assertNotFound();

    // Another LGU's user gets an empty tile where San Juan's parcel is.
    $other = Lgu::create(['name' => 'Municipality of Testville', 'type' => 'Municipality', 'region' => 'Region IV-A', 'psgc_code' => '0405899000']);
    $outsider = User::factory()->create(['lgu_id' => $other->id]);
    $outsider->setLguRole(Role::TaxMapper);
    [$z, $x, $y] = tileAt(121.0401, 14.6001, 16);
    expect($this->actingAs($outsider)->get("/api/tiles/parcels/{$z}/{$x}/{$y}.mvt")->assertOk()->getContent())->toBe('');
    $this->actingAs($this->mapper)->get('/api/tiles/parcels/16/99999999/1.mvt')->assertNotFound();
});

it('answers 304 for a current tile and rebuilds it after a parcel changes', function () {
    [$z, $x, $y] = tileAt(121.0401, 14.6001, 15);
    $url = "/api/tiles/parcels/{$z}/{$x}/{$y}.mvt";
    $first = $this->actingAs($this->mapper)->get($url)->assertOk();
    $etag = $first->headers->get('etag');
    $this->actingAs($this->mapper)->get($url, ['If-None-Match' => $etag])->assertStatus(304);

    $version = ParcelTiles::version($this->lgu->id);
    $this->parcel->update(['classification' => 'C']);
    expect(ParcelTiles::version($this->lgu->id))->toBe($version + 1);
    $after = $this->actingAs($this->mapper)->get($url, ['If-None-Match' => $etag])->assertOk();
    expect($after->headers->get('etag'))->not->toBe($etag);

    // Retired parcels leave the tiles.
    $this->parcel->forceFill(['retired_at' => now()])->save();
    expect($this->actingAs($this->mapper)->get($url)->getContent())->toBe('');
});
