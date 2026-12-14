<?php

use App\Domain\Print\MapSheet;
use App\Enums\Role;
use App\Models\Barangay;
use App\Models\Lgu;
use App\Models\Parcel;
use App\Models\User;
use App\Support\Tenancy\RowLevelSecurity;
use Database\Factories\ParcelFactory;
use Database\Seeders\RolesSeeder;
use Database\Seeders\SanJuanCitySeeder;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;

/* Printed tax map sheets (plan Day 51). Gotenberg is faked; the HTML it would get is checked. */

beforeEach(function () {
    $this->seed([RolesSeeder::class, SanJuanCitySeeder::class]);
    $this->lgu = Lgu::where('psgc_code', SanJuanCitySeeder::PSGC_CODE)->sole();
    $this->barangay = Barangay::withoutGlobalScopes()->where('lgu_id', $this->lgu->id)->firstOrFail();
    foreach (['mapper' => Role::TaxMapper, 'assessor' => Role::Assessor] as $key => $role) {
        $this->{$key} = User::factory()->create(['lgu_id' => $this->lgu->id]);
        $this->{$key}->setLguRole($role);
    }
    Parcel::factory()->create(['lgu_id' => $this->lgu->id, 'barangay_id' => $this->barangay->id, 'pin' => '116-02-021-01-007',
        'classification' => 'R', 'tax_status' => 'paid', 'geom' => ParcelFactory::rectangle(121.0400, 14.6000, 40, 40)]);
    Parcel::factory()->create(['lgu_id' => $this->lgu->id, 'barangay_id' => $this->barangay->id, 'pin' => null,
        'classification' => null, 'geom' => ParcelFactory::rectangle(121.0405, 14.6000, 30, 30)]);
    $this->pdfServiceDown = false;
    Http::fake(['*/forms/chromium/convert/html' => fn () => $this->pdfServiceDown ? Http::response('busy', 503) : Http::response('%PDF-1.7 fake sheet', 200)]);
});

afterEach(fn () => RowLevelSecurity::reset());

/** The HTML page sent to Gotenberg in the last request. */
function sentSheet(): string
{
    $html = '';
    Http::assertSent(function (ClientRequest $request) use (&$html) {
        foreach ($request->data() as $part) {
            if (($part['name'] ?? null) === 'files') {
                $html = (string) $part['contents'];
            }
        }

        return true;
    });

    return $html;
}

function printRequest(array $overrides = []): array
{
    return [
        'bbox' => [121.0395, 14.5995, 121.0412, 14.6006],
        'paper' => 'a4',
        'orientation' => 'landscape',
        'color_by' => 'cls',
        'labels' => true,
        ...$overrides,
    ];
}

it('prints the view as a PDF sheet with title block, legend, scale and parcel numbers', function () {
    $response = $this->actingAs($this->mapper)->postJson('/api/prints/tax-map', printRequest(['title' => 'Index map, Block 7']))->assertOk();
    expect($response->headers->get('content-type'))->toBe('application/pdf')
        ->and($response->headers->get('content-disposition'))->toContain('city-of-san-juan-tax-map-1-')->toContain('.pdf')
        ->and($response->getContent())->toStartWith('%PDF');

    $html = sentSheet();
    expect(substr_count($html, '<path d="M'))->toBeGreaterThanOrEqual(2)
        ->and($html)->toContain('Index map, Block 7')
        ->toContain('City of San Juan')
        ->toContain('Residential (R)')
        ->toContain('Not classified')
        ->toContain('Scale 1:')
        ->toContain('UTM zone 51N')
        ->toContain('>007</text>') // the parcel number, last digits of the PIN
        ->toContain('size: 297mm 210mm')
        ->not->toContain('Paid');
    Http::assertSent(fn (ClientRequest $r) => str_contains($r->url(), 'gotenberg') && collect($r->data())->contains(fn ($p) => ($p['name'] ?? null) === 'paperWidth' && $p['contents'] === '11.6929'));
});

it('prints tax status only for those allowed to see it', function () {
    $this->actingAs($this->mapper)->postJson('/api/prints/tax-map', printRequest(['color_by' => 'tax']))
        ->assertUnprocessable()->assertJsonValidationErrors('color_by');

    $this->actingAs($this->assessor)->postJson('/api/prints/tax-map', printRequest(['color_by' => 'tax']))->assertOk();
    expect(sentSheet())->toContain('Tax status')->toContain('Paid')->toContain('No record');
});

it('keeps to the LGU, checks its input and reports a PDF service failure', function () {
    // Another LGU's parcel in the same place is not drawn, and its barangay cannot be used.
    $other = Lgu::create(['name' => 'Municipality of Testville', 'type' => 'Municipality', 'region' => 'Region IV-A', 'psgc_code' => '0405899000']);
    $otherBarangay = Barangay::withoutGlobalScopes()->create(['lgu_id' => $other->id, 'name' => 'Poblacion', 'psgc_code' => '0405899001']);
    Parcel::factory()->create(['lgu_id' => $other->id, 'barangay_id' => $otherBarangay->id, 'geom' => ParcelFactory::rectangle(121.0402, 14.6002, 20, 20)]);
    $this->actingAs($this->mapper)->postJson('/api/prints/tax-map', printRequest(['labels' => false]))->assertOk();
    expect(substr_count(sentSheet(), '<path d="M'))->toBe(2);
    $this->actingAs($this->mapper)->postJson('/api/prints/tax-map', printRequest(['barangay_id' => $otherBarangay->id]))->assertNotFound();

    $this->actingAs($this->mapper)->postJson('/api/prints/tax-map', printRequest(['paper' => 'b5', 'scale' => 3000]))
        ->assertUnprocessable()->assertJsonValidationErrors(['paper', 'scale']);
    $this->actingAs($this->mapper)->postJson('/api/prints/tax-map', printRequest(['bbox' => [121.05, 14.6, 121.04, 14.61]]))
        ->assertUnprocessable()->assertJsonValidationErrors('bbox');

    $this->pdfServiceDown = true;
    $this->actingAs($this->mapper)->postJson('/api/prints/tax-map', printRequest())->assertStatus(503);

    $this->app['auth']->forgetGuards();
    $this->postJson('/api/prints/tax-map', printRequest())->assertUnauthorized();
});

it('picks a standard scale that fits the view and a round scale bar', function () {
    // 300 m × 200 m in a 400 × 233 mm frame (A3 landscape) needs 1:750, so 1:1000.
    expect(MapSheet::fitScale(300, 200, 400, 233))->toBe(1000)
        ->and(MapSheet::fitScale(4000, 3000, 190, 233))->toBe(25000)
        ->and(MapSheet::fitScale(500000, 500000, 190, 233))->toBe(50000)
        ->and(MapSheet::scaleBarMetres(2500, 400))->toBe(100)
        ->and(MapSheet::scaleBarMetres(1000, 190))->toBe(20)
        ->and(MapSheet::utmSrid(121.03))->toBe(32651)
        ->and(MapSheet::utmSrid(125.6))->toBe(32651)
        ->and(MapSheet::utmSrid(117.5))->toBe(32650);
});
