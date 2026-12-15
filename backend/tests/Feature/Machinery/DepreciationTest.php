<?php

use App\Domain\Machinery\Depreciation;
use App\Models\Machinery;
use Illuminate\Support\Carbon;

/* Machinery depreciation (plan Day 62): RA 7160 sec. 225. */

function machine(array $attributes): Machinery
{
    return (new Machinery)->forceFill([
        'acquisition_cost' => 1_000_000, 'freight_cost' => 50_000, 'installation_cost' => 150_000, 'other_cost' => 0, ...$attributes,
    ]);
}

it('takes the Code\'s 5% a year and 20% floor when the LGU set none', function () {
    expect(Depreciation::settings(['machinery' => ['depreciation_percent_per_year' => null, 'minimum_residual_percent' => null]]))
        ->toBe(['rate' => 5.0, 'floor' => 20.0, 'from_code' => true]);
    // An LGU may depreciate more slowly or keep more, never the other way.
    expect(Depreciation::settings(['machinery' => ['depreciation_percent_per_year' => 4, 'minimum_residual_percent' => 30]]))
        ->toBe(['rate' => 4.0, 'floor' => 30.0, 'from_code' => false]);
    expect(Depreciation::settings(['machinery' => ['depreciation_percent_per_year' => 10, 'minimum_residual_percent' => 5]]))
        ->toMatchArray(['rate' => 5.0, 'floor' => 20.0]);
});

it('depreciates from the original cost by whole years of use, down to the floor', function () {
    $settings = ['rate' => 5.0, 'floor' => 20.0, 'from_code' => true];
    $m = machine(['date_acquired' => Carbon::parse('2017-01-10'), 'date_operated' => Carbon::parse('2018-03-01')]);

    $v = Depreciation::value($m, $settings, Carbon::parse('2026-02-28'));
    expect($v)->toMatchArray(['original_cost' => 1_200_000.0, 'years_used' => 7, 'depreciation_percent' => 35.0, 'value' => 780_000.0, 'floor_reached' => false]);
    expect(Depreciation::value($m, $settings, Carbon::parse('2026-03-01'))['years_used'])->toBe(8);

    // 16 years at 5% reaches the 20% floor, and it stays there.
    expect(Depreciation::value($m, $settings, Carbon::parse('2034-03-01')))->toMatchArray(['years_used' => 16, 'value' => 240_000.0, 'floor_reached' => true]);
    expect(Depreciation::value($m, $settings, Carbon::parse('2050-01-01')))->toMatchArray(['remaining_percent' => 20.0, 'value' => 240_000.0]);
});

it('counts from the date acquired when it was never operated, and not at all without dates', function () {
    $settings = ['rate' => 5.0, 'floor' => 20.0, 'from_code' => true];
    expect(Depreciation::value(machine(['date_acquired' => Carbon::parse('2024-06-01')]), $settings, Carbon::parse('2026-06-01'))['years_used'])->toBe(2)
        ->and(Depreciation::value(machine([]), $settings)['value'])->toBe(1_200_000.0);
});

it('lists the value year by year until the floor', function () {
    $rows = Depreciation::schedule(machine(['date_operated' => Carbon::parse('2020-05-01')]), ['rate' => 5.0, 'floor' => 20.0, 'from_code' => true]);
    expect($rows)->toHaveCount(17)
        ->and($rows[0])->toBe(['year' => 2020, 'years_used' => 0, 'remaining_percent' => 100.0, 'value' => 1_200_000.0])
        ->and($rows[16])->toBe(['year' => 2036, 'years_used' => 16, 'remaining_percent' => 20.0, 'value' => 240_000.0]);
});
