<?php

namespace App\Http\Controllers;

use App\Http\Resources\BarangayResource;
use App\Models\Barangay;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Barangays of the signed-in user's LGU (plan Day 13). The BelongsToLgu scope and row-level
 * security limit every query to that LGU. A super admin has no LGU of their own and gets an
 * empty list until LGU switching exists.
 */
class BarangayController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', Barangay::class);

        if ($request->user()?->lgu_id === null) {
            return BarangayResource::collection(collect());
        }

        return BarangayResource::collection($this->query()->orderBy('name')->get());
    }

    public function show(Barangay $barangay): BarangayResource
    {
        Gate::authorize('view', $barangay);

        return new BarangayResource($this->query()->findOrFail($barangay->id));
    }

    public function store(Request $request): JsonResponse
    {
        Gate::authorize('create', Barangay::class);
        $barangay = Barangay::create($this->validated($request));

        return (new BarangayResource($this->query()->findOrFail($barangay->id)))->response()->setStatusCode(201);
    }

    public function update(Request $request, Barangay $barangay): BarangayResource
    {
        Gate::authorize('update', $barangay);
        $barangay->update($this->validated($request, $barangay));

        return new BarangayResource($this->query()->findOrFail($barangay->id));
    }

    /** Barangay boundaries as GeoJSON for the Tax Map's barangay layer (plan Day 15). */
    public function boundaries(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Barangay::class);

        $features = Barangay::query()->whereNotNull('boundary')->orderBy('name')
            ->select('id', 'name', 'psgc_code', 'boundary_source')
            ->selectRaw('ST_AsGeoJSON(ST_Multi(ST_SimplifyPreserveTopology(boundary, 0.000005)), 6) as geometry')
            ->get()
            ->map(fn (Barangay $b) => [
                'type' => 'Feature',
                'id' => $b->id,
                'properties' => ['id' => $b->id, 'name' => $b->name, 'psgc_code' => $b->psgc_code, 'provisional' => $b->getAttribute('boundary_source') === 'traced'],
                'geometry' => json_decode((string) $b->getAttribute('geometry'), true),
            ]);

        return response()->json(['type' => 'FeatureCollection', 'features' => $features]);
    }

    /**
     * The LGU's outline: its barangay boundaries merged, as one GeoJSON Feature (geometry null
     * until a barangay has a boundary). Provisional while any of them is traced from parcels.
     */
    public function outline(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Barangay::class);

        $row = Barangay::query()->whereNotNull('boundary')
            // Outer edges only: merging leaves sub-metre slivers between neighbours as holes.
            ->selectRaw('ST_AsGeoJSON(ST_Multi(ST_SimplifyPreserveTopology((
                select ST_Collect(ST_MakePolygon(ST_ExteriorRing(d.geom))) from ST_Dump(ST_Union(boundary)) d
            ), 0.000005)), 6) as geometry')
            ->selectRaw("count(*) as barangays, bool_or(boundary_source = 'traced') as provisional")
            ->toBase()->first();

        return response()->json([
            'type' => 'Feature',
            'properties' => [
                'name' => $request->user()?->lgu?->name,
                'barangays' => (int) ($row->barangays ?? 0),
                'provisional' => (bool) ($row->provisional ?? false),
            ],
            'geometry' => isset($row->geometry) ? json_decode((string) $row->geometry, true) : null,
        ]);
    }

    /** @return Builder<Barangay> */
    private function query(): Builder
    {
        return Barangay::query()->select('id', 'lgu_id', 'name', 'psgc_code', 'correspondence_code', 'boundary_source')
            ->selectRaw('boundary is not null as has_boundary');
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?Barangay $barangay = null): array
    {
        $lguId = $request->user()?->lgu_id;
        $unique = fn (string $column) => Rule::unique('barangays', $column)
            ->where('lgu_id', $lguId)->ignore($barangay?->id);

        return $request->validate([
            'name' => [$barangay ? 'sometimes' : 'required', 'string', 'max:255', $unique('name')],
            'psgc_code' => ['nullable', 'string', 'regex:/^\d{10}$/', $unique('psgc_code')],
            'correspondence_code' => ['nullable', 'string', 'regex:/^\d{9}$/', $unique('correspondence_code')],
        ]);
    }
}
