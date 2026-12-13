<?php

use App\Domain\Gis\PostGis;

it('runs spatial queries against PostGIS', function () {
    expect(app(PostGis::class)->version())->toMatch('/^3\./');
});

it('measures a parcel area in square metres via UTM 51N', function () {
    // A ~100 m x 100 m square in San Isidro, Rizal (WGS84).
    $dLat = 100 / 110_574;              // degrees per 100 m of latitude
    $dLng = 100 / (111_320 * cos(deg2rad(14.6512)));
    [$lat, $lng] = [14.6512, 121.1023];

    $square = [
        'type' => 'Polygon',
        'coordinates' => [[
            [$lng, $lat], [$lng + $dLng, $lat], [$lng + $dLng, $lat + $dLat], [$lng, $lat + $dLat], [$lng, $lat],
        ]],
    ];

    expect(app(PostGis::class)->areaSqm($square))->toBeGreaterThan(9_900)->toBeLessThan(10_100);
});
