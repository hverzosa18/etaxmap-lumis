<?php

namespace App\Http\Controllers;

use App\Domain\Gis\BarangayBoundaries;
use App\Models\Barangay;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * A barangay's outline for editing on the Tax Map: the outline in full detail with its
 * earlier versions, and saving a corrected one (System Admins only).
 */
class BarangayBoundaryController extends Controller
{
    /** Earlier outlines listed with the current one. */
    private const VERSIONS = 10;

    public function show(Barangay $barangay): JsonResponse
    {
        Gate::authorize('view', $barangay);

        $current = DB::selectOne(
            'select ST_AsGeoJSON(boundary, 7) as geometry, ST_Area(boundary::geography) / 10000 as ha from barangays where id = ?',
            [$barangay->id],
        );
        $versions = DB::select(
            'select v.id, v.boundary_source, v.replaced_how, v.reason, v.created_at, u.name as replaced_by,
                    ST_AsGeoJSON(v.boundary, 7) as geometry, ST_Area(v.boundary::geography) / 10000 as ha
             from barangay_boundary_versions v left join users u on u.id = v.replaced_by
             where v.barangay_id = ? order by v.id desc limit '.self::VERSIONS,
            [$barangay->id],
        );

        return response()->json(['data' => [
            'id' => $barangay->id,
            'name' => $barangay->name,
            'boundary_source' => $barangay->boundary_source,
            'geometry' => $current?->geometry ? json_decode((string) $current->geometry, true) : null,
            'area_ha' => $current?->ha === null ? null : round((float) $current->ha, 2),
            'versions' => array_map(fn ($v) => [
                'id' => (int) $v->id,
                'boundary_source' => $v->boundary_source,
                'replaced_how' => $v->replaced_how,
                'replaced_by' => $v->replaced_by,
                'reason' => $v->reason,
                'replaced_at' => $v->created_at === null ? null : Carbon::parse($v->created_at)->toIso8601String(),
                'area_ha' => round((float) $v->ha, 2),
                'geometry' => json_decode((string) $v->geometry, true),
            ], $versions),
        ]]);
    }

    /**
     * Saves a corrected outline. If it overlaps a neighbouring barangay or leaves some of the
     * barangay's parcels outside, nothing is saved until the user confirms (accept_warnings).
     */
    public function update(Request $request, Barangay $barangay): JsonResponse
    {
        Gate::authorize('update', $barangay);
        $data = $request->validate([
            'geometry' => ['required', 'array'],
            'geometry.type' => ['required', Rule::in(['Polygon', 'MultiPolygon'])],
            'geometry.coordinates' => ['required', 'array', 'min:1'],
            'reason' => ['nullable', 'string', 'max:200'],
            'accept_warnings' => ['boolean'],
            'restored' => ['boolean'],
        ]);
        $wkb = BarangayBoundaries::prepare($data['geometry']);
        $check = BarangayBoundaries::check($barangay, $wkb);

        $warnings = [];
        if ($check['overlaps'] !== []) {
            $warnings[] = 'The outline overlaps '.implode(', ', array_unique(array_column($check['overlaps'], 'barangay'))).'.';
        }
        if ($check['parcels_outside'] > 0) {
            $n = $check['parcels_outside'];
            $warnings[] = "{$n} of the barangay's ".($n === 1 ? 'parcel lies' : 'parcels lie').' outside it.';
        }
        if ($warnings !== [] && ! ($data['accept_warnings'] ?? false)) {
            return response()->json([
                'message' => implode(' ', $warnings).' Check the outline, or save it anyway.',
                'errors' => ['geometry' => $warnings],
                'check' => $check,
            ], 422);
        }

        $reason = trim((string) ($data['reason'] ?? '')) ?: null;
        BarangayBoundaries::save($barangay, $wkb, $request, ($data['restored'] ?? false) ? 'restored' : 'drawn', $reason);

        return $this->show($barangay->refresh());
    }
}
