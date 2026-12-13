<?php

namespace Database\Factories;

use App\Models\Parcel;
use Clickbar\Magellan\Data\Geometries\MultiPolygon;
use Clickbar\Magellan\Data\Geometries\Polygon;
use Clickbar\Magellan\IO\Parser\Geojson\GeojsonParser;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Parcels need lgu_id and barangay_id from the caller. The default shape is a 20 × 25 m lot in
 * San Juan City.
 *
 * @extends Factory<Parcel>
 */
class ParcelFactory extends Factory
{
    public function definition(): array
    {
        return [
            'classification' => 'R',
            'lot_no' => (string) fake()->numberBetween(1, 999),
            'assessment_status' => 'unassessed',
            'geom' => self::rectangle(121.035 + fake()->randomFloat(5, 0, 0.01), 14.600 + fake()->randomFloat(5, 0, 0.01)),
        ];
    }

    public function withoutGeometry(): static
    {
        return $this->state(fn () => ['geom' => null]);
    }

    /** A width × height metre rectangle whose south-west corner is at lng, lat. */
    public static function rectangle(float $lng, float $lat, float $width = 20, float $height = 25): MultiPolygon
    {
        $dLat = $height / 111320;
        $dLng = $width / (111320 * cos(deg2rad($lat)));

        /** @var Polygon $polygon */
        $polygon = app(GeojsonParser::class)->parse(['type' => 'Polygon', 'coordinates' => [[
            [$lng, $lat], [$lng + $dLng, $lat], [$lng + $dLng, $lat + $dLat], [$lng, $lat + $dLat], [$lng, $lat],
        ]]]);

        return MultiPolygon::make([$polygon], 4326);
    }
}
