<?php

namespace App\Http\Controllers;

use App\Domain\Buildings\BuildingShapes;
use App\Models\Building;
use App\Models\Parcel;
use App\Models\Photo;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Buildings (plan Days 56-58): a parcel's buildings, adding and correcting them, and the
 * buildings in a map view.
 */
class BuildingController extends Controller
{
    /** At most this many buildings in one map view. */
    private const MAP_LIMIT = 5000;

    /** GET /parcels/{parcel}/buildings */
    public function index(Parcel $parcel): JsonResponse
    {
        Gate::authorize('view', $parcel);
        $buildings = Building::where('parcel_id', $parcel->id)->orderBy('id')->get();

        return response()->json(['data' => self::present($buildings->all())]);
    }

    /** POST /parcels/{parcel}/buildings */
    public function store(Request $request, Parcel $parcel): JsonResponse
    {
        Gate::authorize('create', [Building::class, $parcel]);
        $data = $request->validate(self::rules(false));
        $wkb = isset($data['geometry']) ? BuildingShapes::prepare($data['geometry']) : null;
        /** @var User $user */
        $user = $request->user();

        $building = DB::transaction(function () use ($data, $parcel, $wkb, $user) {
            $b = Building::create([...self::fields($data), 'lgu_id' => $parcel->lgu_id, 'parcel_id' => $parcel->id, 'created_by' => $user->id]);
            BuildingShapes::store($b, $wkb);

            return $b;
        });

        return response()->json(['data' => self::present([$building->refresh()])[0]], 201);
    }

    /** GET /buildings/{building} */
    public function show(Building $building): JsonResponse
    {
        Gate::authorize('view', $building);

        return response()->json(['data' => self::present([$building])[0]]);
    }

    /** PATCH /buildings/{building} {version, ...}: geometry null removes the shape. */
    public function update(Request $request, Building $building): JsonResponse
    {
        Gate::authorize('update', $building);
        $data = $request->validate(self::rules(true));
        $wkb = isset($data['geometry']) ? BuildingShapes::prepare($data['geometry']) : null;

        $saved = DB::transaction(function () use ($building, $data, $wkb) {
            $locked = Building::whereKey($building->id)->lockForUpdate()->firstOrFail();
            abort_if($locked->version !== (int) $data['version'], 409, 'Someone else changed this building since you opened it. Reload it, then try again.');
            $locked->fill(self::fields($data));
            if (array_key_exists('geometry', $data)) {
                BuildingShapes::store($locked, $wkb);
                // The footprint area stands for the shape in the audit log.
                $area = DB::scalar('select footprint_area_sqm from buildings where id = ?', [$locked->id]);
                $locked->footprint_area_sqm = $area === null ? null : (float) $area;
                $locked->setAttribute('updated_at', now());
            }
            $locked->save();

            return $locked;
        });

        return response()->json(['data' => self::present([$saved->refresh()])[0]]);
    }

    /** DELETE /buildings/{building} */
    public function destroy(Building $building): JsonResponse
    {
        Gate::authorize('delete', $building);
        DB::transaction(function () use ($building) {
            PhotoController::remove(Photo::where('photoable_type', 'building')->where('photoable_id', $building->id)->get()->all());
            $building->delete();
        });

        return response()->json(null, 204);
    }

    /** GET /buildings/map?bbox=w,s,e,n: the buildings in a map view, as GeoJSON. */
    public function map(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Parcel::class);
        $data = $request->validate(['bbox' => ['required', 'string', 'regex:/^-?\d+(\.\d+)?(,-?\d+(\.\d+)?){3}$/']]);
        [$w, $s, $e, $n] = array_map('floatval', explode(',', $data['bbox']));
        /** @var User $user */
        $user = $request->user();
        abort_if($user->lgu_id === null, 422, 'Your account has no LGU.');

        $rows = DB::select(
            'select b.id, b.parcel_id, b.kind, b.label, b.floors, ST_AsGeoJSON(b.geom, 7) as geometry
             from app_building_ids_in_box(?, ST_MakeEnvelope(?, ?, ?, ?, 4326)) as hit(id)
             join buildings b on b.id = hit.id
             join parcels p on p.id = b.parcel_id and p.retired_at is null
             where b.lgu_id = ?
             order by b.id limit '.(self::MAP_LIMIT + 1),
            [$user->lgu_id, $w, $s, $e, $n, $user->lgu_id],
        );
        $truncated = count($rows) > self::MAP_LIMIT;

        return response()->json([
            'type' => 'FeatureCollection',
            'truncated' => $truncated,
            'features' => array_map(fn ($r) => [
                'type' => 'Feature',
                'id' => (int) $r->id,
                'properties' => ['id' => (int) $r->id, 'parcel_id' => (int) $r->parcel_id, 'kind' => $r->kind, 'label' => $r->label, 'floors' => $r->floors === null ? null : (int) $r->floors],
                'geometry' => json_decode((string) $r->geometry, true),
            ], array_slice($rows, 0, self::MAP_LIMIT)),
        ]);
    }

    /** GET /buildings/options: the lists the building form chooses from. */
    public function options(): JsonResponse
    {
        Gate::authorize('viewAny', Parcel::class);
        $list = fn (array $a) => array_map(fn ($k, $v) => ['value' => $k, 'label' => $v], array_keys($a), $a);

        return response()->json(['data' => [
            'kinds' => $list(Building::KINDS),
            'structures' => $list(Building::STRUCTURES),
            'conditions' => $list(Building::CONDITIONS),
        ]]);
    }

    /** @return array<string, mixed> */
    private static function rules(bool $updating): array
    {
        $sometimes = $updating ? 'sometimes' : 'nullable';

        return [
            'version' => $updating ? ['required', 'integer'] : ['prohibited'],
            'kind' => [$updating ? 'sometimes' : 'required', 'string', Rule::in(array_keys(Building::KINDS))],
            'label' => [$sometimes, 'nullable', 'string', 'max:100'],
            'floors' => [$sometimes, 'nullable', 'integer', 'min:1', 'max:200'],
            'floor_area_sqm' => [$sometimes, 'nullable', 'numeric', 'min:0', 'max:10000000'],
            'year_built' => [$sometimes, 'nullable', 'integer', 'min:1800', 'max:'.(now()->year + 1)],
            'structure' => [$sometimes, 'nullable', 'string', Rule::in(array_keys(Building::STRUCTURES))],
            'condition' => [$sometimes, 'nullable', 'string', Rule::in(array_keys(Building::CONDITIONS))],
            'remarks' => [$sometimes, 'nullable', 'string', 'max:1000'],
            'geometry' => [$sometimes, 'nullable', 'array'],
            'geometry.type' => ['required_with:geometry', Rule::in(['Point', 'Polygon', 'MultiPolygon'])],
            'geometry.coordinates' => ['required_with:geometry', 'array', 'min:1'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function fields(array $data): array
    {
        return array_intersect_key($data, array_flip(['kind', 'label', 'floors', 'floor_area_sqm', 'year_built', 'structure', 'condition', 'remarks']));
    }

    /**
     * @param  list<Building>  $buildings
     * @return list<array<string, mixed>>
     */
    public static function present(array $buildings): array
    {
        $shapes = BuildingShapes::shapes(array_map(fn (Building $b) => $b->id, $buildings));
        $photos = DB::table('photos')->where('photoable_type', 'building')->whereIn('photoable_id', array_map(fn (Building $b) => $b->id, $buildings))
            ->groupBy('photoable_id')->selectRaw('photoable_id, count(*) as n')->pluck('n', 'photoable_id');

        return array_map(fn (Building $b) => [
            'id' => $b->id,
            'parcel_id' => $b->parcel_id,
            'label' => $b->label,
            'kind' => $b->kind,
            'floors' => $b->floors,
            'floor_area_sqm' => $b->floor_area_sqm,
            'year_built' => $b->year_built,
            'structure' => $b->structure,
            'condition' => $b->condition,
            'remarks' => $b->remarks,
            'footprint_area_sqm' => $b->footprint_area_sqm,
            'geometry' => $shapes[$b->id]['geometry'] ?? null,
            'warnings' => BuildingShapes::warnings($shapes[$b->id]['outside'] ?? null),
            'photos' => (int) ($photos[$b->id] ?? 0),
            'version' => $b->version,
            'updated_at' => $b->updated_at?->toIso8601String(),
        ], $buildings);
    }
}
