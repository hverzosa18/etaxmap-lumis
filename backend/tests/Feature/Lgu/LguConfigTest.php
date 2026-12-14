<?php

use App\Domain\Lgus\LguConfig;
use App\Enums\Role;
use App\Models\Lgu;
use App\Models\User;
use Database\Seeders\RolesSeeder;
use Database\Seeders\SanJuanCitySeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->seed([RolesSeeder::class, SanJuanCitySeeder::class]);
    $this->lgu = Lgu::where('psgc_code', SanJuanCitySeeder::PSGC_CODE)->sole();
    $this->admin = User::factory()->create(['lgu_id' => $this->lgu->id]);
    $this->admin->setLguRole(Role::SystemAdmin);
    $this->viewer = User::factory()->create(['lgu_id' => $this->lgu->id]);
    $this->viewer->setLguRole(Role::Viewer);
});

function validConfig(array $overrides = []): array
{
    return array_replace_recursive(LguConfig::defaults(), [
        'tax_rates' => ['basic_percent' => 2, 'sef_percent' => 1],
        'active_smv' => ['ordinance_no' => 'Ord. No. 12, s. 2024', 'effective_year' => 2025],
    ], $overrides);
}

it('returns the LGU with a complete default config', function () {
    $this->actingAs($this->viewer)->getJson('/api/lgu')
        ->assertOk()
        ->assertJsonPath('data.name', 'City of San Juan')
        ->assertJsonPath('data.config.pin_format.segments.2.key', 'barangay')
        ->assertJsonPath('data.config.classifications.0.code', 'R')
        ->assertJsonPath('data.config.tax_rates.basic_percent', null);
});

it('lets a System Admin save a valid config', function () {
    $this->actingAs($this->admin)->putJson('/api/lgu/config', ['config' => validConfig()])
        ->assertOk()
        ->assertJsonPath('data.config.tax_rates.basic_percent', 2)
        ->assertJsonPath('data.config.active_smv.effective_year', 2025);

    expect($this->lgu->fresh()->config['tax_rates']['sef_percent'])->toBe(1);
});

it('rejects a config that breaks the schema', function (array $bad, string $where) {
    $response = $this->actingAs($this->admin)->putJson('/api/lgu/config', ['config' => $bad])
        ->assertUnprocessable();

    expect(implode(' ', $response->json('errors.config')))->toContain($where);
})->with([
    'basic rate above the 2% cap' => [fn () => validConfig(['tax_rates' => ['basic_percent' => 2.5]]), 'tax_rates.basic_percent'],
    'lower-case class code' => [fn () => validConfig(['classifications' => [['code' => 'r', 'name' => 'Res', 'color' => '#FFFFFF']]]), 'classifications'],
    'bad colour' => [fn () => validConfig(['classifications' => [['code' => 'R', 'name' => 'Res', 'color' => 'yellow']]]), 'color'],
    'unknown key' => [fn () => validConfig() + ['surprise' => true], 'surprise'],
    'bad map colour' => [fn () => validConfig(['map_colors' => ['tax' => ['delinquent' => 'red']]]), 'map_colors.tax.delinquent'],
    'missing section' => [fn () => array_merge(validConfig(), ['pin_format' => ['separator' => '-', 'segments' => [
        ['key' => 'province', 'length' => 3], ['key' => 'barangay', 'length' => 3], ['key' => 'parcel', 'length' => 3],
    ]]]), 'section segment is required'],
]);

it('keeps map colours by status per LGU (plan Day 47)', function () {
    $this->actingAs($this->viewer)->getJson('/api/lgu')
        ->assertJsonPath('data.config.map_colors.assessment.assessed', '#BFE3C9');
    $this->actingAs($this->admin)->putJson('/api/lgu/config', ['config' => validConfig(['map_colors' => ['tax' => ['delinquent' => '#B42318']]])])
        ->assertOk()
        ->assertJsonPath('data.config.map_colors.tax.delinquent', '#B42318')
        ->assertJsonPath('data.config.map_colors.tax.paid', '#BFD8F0');
});

it('rejects duplicate classification codes', function () {
    $config = validConfig();
    $config['classifications'] = [
        ['code' => 'R', 'name' => 'Residential', 'color' => '#FFFFFF'],
        ['code' => 'R', 'name' => 'Also residential', 'color' => '#000000'],
    ];

    $this->actingAs($this->admin)->putJson('/api/lgu/config', ['config' => $config])
        ->assertUnprocessable()
        ->assertJsonPath('errors.config.0', 'classifications: each code must be used once.');
});

it('does not let other roles change the config or profile', function () {
    $this->actingAs($this->viewer)->putJson('/api/lgu/config', ['config' => validConfig()])->assertForbidden();
    $this->actingAs($this->viewer)->patchJson('/api/lgu', ['office_name' => 'Hacked'])->assertForbidden();
});

it('lets a System Admin edit the office name but not the LGU identity', function () {
    $this->actingAs($this->admin)->patchJson('/api/lgu', ['office_name' => 'City Assessor\'s Office', 'name' => 'Renamed', 'psgc_code' => '0000000000'])
        ->assertOk()
        ->assertJsonPath('data.office_name', 'City Assessor\'s Office')
        ->assertJsonPath('data.name', 'City of San Juan')
        ->assertJsonPath('data.psgc_code', SanJuanCitySeeder::PSGC_CODE);
});

it('uploads, serves and removes the logo', function () {
    Storage::fake('s3');

    $url = $this->actingAs($this->admin)
        ->post('/api/lgu/logo', ['logo' => UploadedFile::fake()->image('seal.png', 256, 256)], ['Accept' => 'application/json'])
        ->assertOk()
        ->json('data.logo_url');

    expect($url)->toStartWith('/api/lgu/logo?v=');
    Storage::disk('s3')->assertExists($this->lgu->fresh()->logo_path);

    $this->actingAs($this->viewer)->get('/api/lgu/logo')->assertOk();
    $this->actingAs($this->admin)->getJson('/api/auth/me')->assertJsonPath('data.lgu.logo_url', $url);

    $path = $this->lgu->fresh()->logo_path;
    $this->actingAs($this->admin)->deleteJson('/api/lgu/logo')->assertOk()->assertJsonPath('data.logo_url', null);
    Storage::disk('s3')->assertMissing($path);
});

it('rejects a logo that is not an image', function () {
    Storage::fake('s3');

    $this->actingAs($this->admin)
        ->post('/api/lgu/logo', ['logo' => UploadedFile::fake()->create('seal.pdf', 10, 'application/pdf')], ['Accept' => 'application/json'])
        ->assertUnprocessable();
});
