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
use Illuminate\Validation\ValidationException;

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
        // Inventory counts of active parcels (plan Day 73), in one pass over each table.
        return Barangay::query()->select('id', 'lgu_id', 'name', 'psgc_code', 'correspondence_code', 'boundary_source', 'pin_codes')
            ->selectRaw('boundary is not null as has_boundary')
            ->selectRaw('coalesce(pc.parcels, 0) as parcels, coalesce(pc.without_pin, 0) as parcels_without_pin, coalesce(pc.without_geometry, 0) as parcels_without_geometry')
            ->selectRaw('coalesce(bc.buildings, 0) as buildings, coalesce(zc.businesses, 0) as businesses')
            ->leftJoinSub(
                'select barangay_id, count(*) as parcels, count(*) filter (where pin is null) as without_pin, count(*) filter (where geom is null) as without_geometry
                 from parcels where retired_at is null group by barangay_id', 'pc', 'pc.barangay_id', '=', 'barangays.id')
            ->leftJoinSub(
                'select p.barangay_id, count(*) as buildings from buildings b join parcels p on p.id = b.parcel_id
                 where p.retired_at is null group by p.barangay_id', 'bc', 'bc.barangay_id', '=', 'barangays.id')
            ->leftJoinSub(
                "select p.barangay_id, count(*) as businesses from businesses z join parcels p on p.id = z.parcel_id
                 where p.retired_at is null and z.permit_status <> 'closed' group by p.barangay_id", 'zc', 'zc.barangay_id', '=', 'barangays.id');
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?Barangay $barangay = null): array
    {
        $lguId = $request->user()?->lgu_id;
        $unique = fn (string $column) => Rule::unique('barangays', $column)
            ->where('lgu_id', $lguId)->ignore($barangay?->id);

        $data = $request->validate([
            'name' => [$barangay ? 'sometimes' : 'required', 'string', 'max:255', $unique('name')],
            'psgc_code' => ['nullable', 'string', 'regex:/^\d{10}$/', $unique('psgc_code')],
            'correspondence_code' => ['nullable', 'string', 'regex:/^\d{9}$/', $unique('correspondence_code')],
            // The barangay's fixed PIN segments, e.g. {"district": "01", "barangay": "003"} (plan Day 38).
            'pin_codes' => ['sometimes', 'array'],
            'pin_codes.*' => ['nullable', 'string', 'regex:/^\d{1,5}$/'],
        ], ['pin_codes.*.regex' => 'PIN codes are 1 to 5 digits.']);
        if (isset($data['pin_codes'])) {
            $keys = ['province', 'municipality', 'district', 'barangay'];
            $unknown = array_diff(array_keys($data['pin_codes']), $keys);
            if ($unknown !== []) {
                throw ValidationException::withMessages(['pin_codes' => 'PIN codes can be set for '.implode(', ', $keys).'.']);
            }
            $data['pin_codes'] = array_filter($data['pin_codes'], fn ($v) => $v !== null && $v !== '');
        }

        return $data;
    }
}
