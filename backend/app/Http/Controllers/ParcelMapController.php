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

    /**
     * bbox=minLng,minLat,maxLng,maxLat (WGS 84). Optional filters: barangay_id, classification.
     */
    public function __invoke(Request $request): Response
    {
        Gate::authorize('viewAny', Parcel::class);
        $data = $request->validate([
            'bbox' => ['required', 'string'],
            'barangay_id' => ['nullable', 'integer'],
            'classification' => ['nullable', 'string', 'max:4'],
        ]);
        $bbox = $this->bbox($data['bbox']);

        /** @var User $user */
        $user = $request->user();
        $withTax = Gate::allows('viewTaxStatus', Parcel::class);

        $where = ['p.lgu_id = ?', 'p.geom is not null', 'p.geom && ST_MakeEnvelope(?, ?, ?, ?, 4326)'];
        $bindings = [$user->lgu_id, ...$bbox];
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
                           'geometry', ST_AsGeoJSON(p.geom, 7)::json,
                           'properties', json_build_object(
                               'id', p.id,
                               'pin', p.pin,
                               'barangay_id', p.barangay_id,
                               'section', p.section,
                               'lot_no', p.lot_no,
                               'classification', p.classification,
                               'assessment_status', p.assessment_status,
                               {$taxColumn}
                               'owner', o.name,
                               'area_sqm', p.area_sqm
                           )
                       ) as feature
                from parcels p
                left join owners o on o.id = p.owner_id
                where ".implode(' and ', $where)."
                order by p.id
                limit {$limit}
             ) f",
            $bindings,
        );

        return response((string) $json, 200, ['Content-Type' => 'application/geo+json']);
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
