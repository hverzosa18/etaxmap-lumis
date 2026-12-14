<?php

namespace App\Http\Controllers;

use App\Models\Parcel;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Parcels in a map view as GeoJSON (plan Day 18). PostgreSQL builds the whole
 * FeatureCollection (ST_AsGeoJSON + json_build_object), so PHP never decodes thousands of
 * shapes; the response is passed through as text.
 */
class ParcelMapController extends Controller
{
    /** Most parcels returned for one view; the client zooms in for more. */
    public const MAX_FEATURES = 10000;

    /** From this zoom level up, shapes are sent as drawn, with no simplification. */
    public const FULL_DETAIL_ZOOM = 19;

    /**
     * bbox=minLng,minLat,maxLng,maxLat (WGS 84). Optional: zoom (the map's zoom level, so shapes
     * are simplified to what a screen at that zoom can show), barangay_id, classification.
     */
    public function __invoke(Request $request): Response
    {
        Gate::authorize('viewAny', Parcel::class);
        $data = $request->validate([
            'bbox' => ['required', 'string'],
            'barangay_id' => ['nullable', 'integer'],
            'classification' => ['nullable', 'string', 'max:4'],
            'zoom' => ['nullable', 'integer', 'min:0', 'max:24'],
        ]);
        [$tolerance, $decimals] = self::detailFor(isset($data['zoom']) ? (int) $data['zoom'] : null);
        $shape = $tolerance > 0 ? "ST_SimplifyPreserveTopology(p.geom, {$tolerance})" : 'p.geom';
        $bbox = $this->bbox($data['bbox']);

        /** @var User $user */
        $user = $request->user();
        $withTax = Gate::allows('viewTaxStatus', Parcel::class);

        $where = ['p.lgu_id = ?', 'p.retired_at is null', 'p.geom is not null'];
        $bindings = [$user->lgu_id, ...$bbox, $user->lgu_id];
        if (isset($data['barangay_id'])) {
            $where[] = 'p.barangay_id = ?';
            $bindings[] = $data['barangay_id'];
        }
        if (isset($data['classification'])) {
            $where[] = 'p.classification = ?';
            $bindings[] = $data['classification'];
        }
        $taxColumn = $withTax ? "'tax_status', p.tax_status," : '';
        $limit = self::MAX_FEATURES + 1;

        $json = DB::scalar(
            "select json_build_object(
                'type', 'FeatureCollection',
                'truncated', count(*) > ".self::MAX_FEATURES.",
                'features', coalesce(json_agg(f.feature) filter (where f.n <= ".self::MAX_FEATURES."), '[]'::json)
             )::text
             from (
                select row_number() over (order by p.id) as n,
                       json_build_object(
                           'type', 'Feature',
                           'id', p.id,
                           'geometry', ST_AsGeoJSON({$shape}, {$decimals})::json,
                           -- Only what drawing and colouring need; the details panel loads the rest
                           -- for one parcel. Each extra field costs seconds on a slow connection.
                           'properties', json_build_object(
                               {$taxColumn}
                               'id', p.id,
                               'pin', p.pin,
                               'classification', p.classification,
                               'assessment_status', p.assessment_status
                           )
                       ) as feature
                -- The spatial index, despite row-level security (migration 2026_12_29_000100).
                from app_parcel_ids_in_box(?, ST_MakeEnvelope(?, ?, ?, ?, 4326)) as hit(id)
                join parcels p on p.id = hit.id
                where ".implode(' and ', $where)."
                order by p.id
                limit {$limit}
             ) f",
            $bindings,
        );

        return response((string) $json, 200, ['Content-Type' => 'application/geo+json']);
    }

    /**
     * Simplification tolerance (degrees) and coordinate decimals for a zoom level: about half a
     * screen pixel, so the simplified shape looks the same as the original at that zoom.
     * Areas and saved shapes are never simplified; only what is sent to draw the map.
     *
     * @return array{0: float, 1: int}
     */
    public static function detailFor(?int $zoom): array
    {
        if ($zoom === null || $zoom >= self::FULL_DETAIL_ZOOM) {
            return [0.0, 7];
        }
        $degreesPerPixel = 360 / (256 * 2 ** $zoom);
        $decimals = max(5, min(7, (int) ceil(-log10($degreesPerPixel)) + 1));

        return [round($degreesPerPixel / 2, 10), $decimals];
    }

    /** @return array{0: float, 1: float, 2: float, 3: float} */
    private function bbox(string $value): array
    {
        $parts = array_map('trim', explode(',', $value));
        $nums = array_map(fn ($p) => is_numeric($p) ? (float) $p : null, $parts);
        if (count($nums) !== 4 || in_array(null, $nums, true)) {
            throw ValidationException::withMessages(['bbox' => 'Give bbox as minLng,minLat,maxLng,maxLat.']);
        }
        [$minLng, $minLat, $maxLng, $maxLat] = $nums;
        if ($minLng < -180 || $maxLng > 180 || $minLat < -90 || $maxLat > 90 || $minLng >= $maxLng || $minLat >= $maxLat) {
            throw ValidationException::withMessages(['bbox' => 'The bbox is not a valid longitude/latitude box.']);
        }

        return [$minLng, $minLat, $maxLng, $maxLat];
    }
}
