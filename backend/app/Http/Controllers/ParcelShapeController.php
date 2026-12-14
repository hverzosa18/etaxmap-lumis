<?php

namespace App\Http\Controllers;

use App\Domain\Gis\OverlapChecker;
use App\Domain\Gis\PostGis;
use App\Domain\Lgus\LguConfig;
use App\Http\Requests\SaveParcelRequest;
use App\Models\Parcel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/** Checks on drawn shapes and a parcel's earlier shapes (plan Days 32 and 34). */
class ParcelShapeController extends Controller
{
    /**
     * Parcels a shape would overlap by more than the LGU's tolerance, and the barangay it lies
     * in, before it is saved. ignore_parcel_id leaves out the parcel being edited.
     */
    public function check(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Parcel::class);
        $data = $request->validate([
            'geometry' => ['required', 'array'],
            'geometry.type' => ['required', 'in:Polygon,MultiPolygon'],
            'geometry.coordinates' => ['required', 'array', 'min:1'],
            'ignore_parcel_id' => ['nullable', 'integer'],
        ]);
        if (app(PostGis::class)->inspect($data['geometry']) === null) {
            return response()->json(['message' => 'The shape could not be read.', 'errors' => ['geometry' => ['The shape could not be read.']]], 422);
        }
        $lguId = (int) $request->user()?->lgu_id;
        $tolerance = SaveParcelRequest::overlapTolerance(LguConfig::resolve($request->user()?->lgu?->config));
        $overlaps = OverlapChecker::find($lguId, $data['geometry'], $data['ignore_parcel_id'] ?? null, $tolerance);

        return response()->json(['data' => [
            'tolerance_sqm' => $tolerance,
            'barangay_id' => OverlapChecker::barangayFor($lguId, $data['geometry']),
            'overlaps' => OverlapChecker::featureCollection($overlaps),
        ]]);
    }

    /** The parcel's earlier shapes, newest first, with who replaced each and when. */
    public function versions(Parcel $parcel): JsonResponse
    {
        Gate::authorize('view', $parcel);

        $rows = DB::select(<<<'SQL'
            SELECT v.id, v.version, v.area_sqm, v.replaced_at, u.name AS replaced_by, ST_AsGeoJSON(v.geom, 7) AS geometry
            FROM parcel_geometry_versions v LEFT JOIN users u ON u.id = v.replaced_by
            WHERE v.parcel_id = ? ORDER BY v.version DESC LIMIT 50
            SQL, [$parcel->id]);

        return response()->json(['data' => array_map(fn ($r) => [
            'id' => (int) $r->id,
            'version' => (int) $r->version,
            'area_sqm' => $r->area_sqm === null ? null : round((float) $r->area_sqm, 2),
            'replaced_by' => $r->replaced_by,
            'replaced_at' => $r->replaced_at,
            'geometry' => json_decode((string) $r->geometry, true),
        ], $rows)]);
    }
}
