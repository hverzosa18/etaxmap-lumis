<?php

namespace App\Http\Controllers;

use App\Domain\Businesses\BusinessRecords;
use App\Models\Building;
use App\Models\Business;
use App\Models\Parcel;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Businesses (plan Days 66-67): a parcel's businesses, adding and correcting them, linking ones
 * not yet on a parcel, and the businesses in a map view.
 */
class BusinessController extends Controller
{
    private const MAP_LIMIT = 5000;

    /** GET /parcels/{parcel}/businesses */
    public function index(Parcel $parcel): JsonResponse
    {
        Gate::authorize('view', $parcel);
        $items = Business::with('building:id,label,kind')->where('parcel_id', $parcel->id)
            ->orderByRaw("case permit_status when 'active' then 0 when 'expired' then 1 else 2 end")->orderBy('name')->get();

        return response()->json(['data' => self::present($items->all())]);
    }

    /** GET /businesses?unlinked=1&q=: businesses not on a parcel yet, to link; or all, by name. */
    public function search(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Business::class);
        $data = $request->validate(['q' => ['nullable', 'string', 'max:100'], 'unlinked' => ['sometimes', 'boolean']]);
        $q = Business::query()->with('building:id,label,kind');
        if ($request->boolean('unlinked')) {
            $q->whereNull('parcel_id');
        }
        $term = trim((string) ($data['q'] ?? ''));
        if ($term !== '') {
            $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $term).'%';
            $q->where(fn ($w) => $w->where('name', 'ilike', $like)->orWhere('bpls_id', 'ilike', $like)->orWhere('address', 'ilike', $like)->orWhere('owner_name', 'ilike', $like));
        }
        $total = (clone $q)->count();

        return response()->json(['data' => self::present($q->orderBy('name')->limit(50)->get()->all()), 'meta' => ['total' => $total]]);
    }

    /** POST /parcels/{parcel}/businesses: a business recorded by hand on a parcel. */
    public function store(Request $request, Parcel $parcel): JsonResponse
    {
        Gate::authorize('create', Business::class);
        abort_unless($parcel->lgu_id === $request->user()?->lgu_id, 403);
        abort_if($parcel->isRetired(), 403, 'Retired parcels are read-only.');
        $data = $request->validate([...self::rules(false), 'building_id' => ['nullable', 'integer']], BusinessRecords::messages());
        $this->checkBuilding($data['building_id'] ?? null, $parcel->id);
        /** @var User $user */
        $user = $request->user();

        $b = DB::transaction(function () use ($data, $parcel, $user) {
            $b = Business::create([
                ...array_intersect_key($data, array_flip(Business::FIELDS)),
                'kind' => $data['kind'] ?? 'other', 'permit_status' => $data['permit_status'] ?? 'active',
                'lgu_id' => $parcel->lgu_id, 'parcel_id' => $parcel->id, 'building_id' => $data['building_id'] ?? null,
                'parcel_link' => 'manual', 'source' => 'manual', 'created_by' => $user->id,
            ]);
            BusinessRecords::refreshPoints([$b->id]);

            return $b;
        });

        return response()->json(['data' => self::present([$b->refresh()->load('building:id,label,kind')])[0]], 201);
    }

    /** GET /businesses/{business} */
    public function show(Business $business): JsonResponse
    {
        Gate::authorize('view', $business);

        return response()->json(['data' => self::present([$business->load('building:id,label,kind')])[0]]);
    }

    /** PATCH /businesses/{business} {version, ...}: parcel_id links it to a parcel (or null unlinks). */
    public function update(Request $request, Business $business): JsonResponse
    {
        Gate::authorize('update', $business);
        $data = $request->validate([
            ...self::rules(true),
            'version' => ['required', 'integer'],
            'parcel_id' => ['sometimes', 'nullable', 'integer'],
            'building_id' => ['sometimes', 'nullable', 'integer'],
        ], BusinessRecords::messages());

        $saved = DB::transaction(function () use ($business, $data) {
            $b = Business::whereKey($business->id)->lockForUpdate()->firstOrFail();
            abort_if($b->version !== (int) $data['version'], 409, 'Someone else changed this business since you opened it. Reload it, then try again.');
            if (array_key_exists('parcel_id', $data) && $data['parcel_id'] !== $b->parcel_id) {
                if ($data['parcel_id'] !== null) {
                    $parcel = Parcel::whereKey((int) $data['parcel_id'])->whereNull('retired_at')->first();
                    abort_if($parcel === null, 422, 'Choose an active parcel.');
                }
                $b->parcel_id = $data['parcel_id'];
                $b->parcel_link = $data['parcel_id'] === null ? null : 'manual';
                $b->building_id = null;
            }
            if (array_key_exists('building_id', $data)) {
                $this->checkBuilding($data['building_id'], $b->parcel_id);
                $b->building_id = $data['building_id'];
            }
            $b->fill(array_intersect_key($data, array_flip(Business::FIELDS)))->save();
            BusinessRecords::refreshPoints([$b->id]);

            return $b;
        });

        return response()->json(['data' => self::present([$saved->refresh()->load('building:id,label,kind')])[0]]);
    }

    /** DELETE /businesses/{business} */
    public function destroy(Business $business): JsonResponse
    {
        Gate::authorize('delete', $business);
        $business->delete();

        return response()->json(null, 204);
    }

    /** GET /businesses/map?bbox=w,s,e,n: businesses in a map view, closed ones left out. */
    public function map(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Business::class);
        $data = $request->validate(['bbox' => ['required', 'string', 'regex:/^-?\d+(\.\d+)?(,-?\d+(\.\d+)?){3}$/']]);
        [$w, $s, $e, $n] = array_map('floatval', explode(',', $data['bbox']));
        /** @var User $user */
        $user = $request->user();
        $rows = DB::select(
            "select b.id, b.parcel_id, b.name, b.kind, b.permit_status, ST_X(b.map_point) as lng, ST_Y(b.map_point) as lat
             from app_business_ids_in_box(?, ST_MakeEnvelope(?, ?, ?, ?, 4326)) as hit(id)
             join businesses b on b.id = hit.id
             where b.lgu_id = ? and b.permit_status <> 'closed'
             order by b.id limit ".(self::MAP_LIMIT + 1),
            [$user->lgu_id, $w, $s, $e, $n, $user->lgu_id],
        );

        return response()->json([
            'truncated' => count($rows) > self::MAP_LIMIT,
            'data' => array_map(fn ($r) => [
                'id' => (int) $r->id, 'parcel_id' => $r->parcel_id === null ? null : (int) $r->parcel_id, 'name' => $r->name,
                'kind' => $r->kind, 'permit_status' => $r->permit_status, 'lat' => (float) $r->lat, 'lng' => (float) $r->lng,
            ], array_slice($rows, 0, self::MAP_LIMIT)),
        ]);
    }

    /** GET /businesses/options */
    public function options(): JsonResponse
    {
        Gate::authorize('viewAny', Business::class);
        $list = fn (array $a) => array_map(fn ($k, $v) => ['value' => $k, 'label' => $v], array_keys($a), $a);

        return response()->json(['data' => [
            'kinds' => $list(Business::KINDS),
            'statuses' => $list(Business::STATUSES),
            'unlinked' => Business::whereNull('parcel_id')->count(),
        ]]);
    }

    /** @return array<string, mixed> */
    private static function rules(bool $updating): array
    {
        $rules = BusinessRecords::rules(false, $updating);
        unset($rules['pin'], $rules['lat'], $rules['lng']);
        // A BPLS ID is unique within the LGU.
        $rules['bpls_id'][] = Rule::unique('businesses', 'bpls_id')->where('lgu_id', request()->user()?->lgu_id)->ignore(request()->route('business'));

        return $rules;
    }

    private function checkBuilding(mixed $buildingId, ?int $parcelId): void
    {
        if ($buildingId !== null && ($parcelId === null || ! Building::whereKey((int) $buildingId)->where('parcel_id', $parcelId)->exists())) {
            abort(response()->json(['message' => 'Choose a building on this parcel.', 'errors' => ['building_id' => ['Choose a building on this parcel.']]], 422));
        }
    }

    /**
     * @param  list<Business>  $items
     * @return list<array<string, mixed>>
     */
    public static function present(array $items): array
    {
        $ids = array_map(fn (Business $b) => $b->id, $items);
        $where = $ids === [] ? collect() : collect(DB::select(
            'select b.id, ST_Y(b.location) as lat, ST_X(b.location) as lng, p.pin from businesses b left join parcels p on p.id = b.parcel_id where b.id in ('.implode(',', array_fill(0, count($ids), '?')).')',
            $ids,
        ))->keyBy('id');

        return array_map(fn (Business $b) => [
            'id' => $b->id,
            'parcel_id' => $b->parcel_id,
            'pin' => $where[$b->id]->pin ?? null,
            'building_id' => $b->building_id,
            'building' => $b->relationLoaded('building') && $b->building ? ($b->building->label ?? Building::KINDS[$b->building->kind] ?? $b->building->kind) : null,
            'bpls_id' => $b->bpls_id,
            'name' => $b->name,
            'owner_name' => $b->owner_name,
            'tin' => $b->tin,
            'line_of_business' => $b->line_of_business,
            'kind' => $b->kind,
            'address' => $b->address,
            'permit_no' => $b->permit_no,
            'permit_year' => $b->permit_year,
            'permit_status' => $b->permit_status,
            'employees' => $b->employees,
            'capital' => $b->capital,
            'gross_sales' => $b->gross_sales,
            'registered_on' => $b->registered_on?->toDateString(),
            'remarks' => $b->remarks,
            'location' => isset($where[$b->id]) && $where[$b->id]->lat !== null ? ['lat' => (float) $where[$b->id]->lat, 'lng' => (float) $where[$b->id]->lng] : null,
            'parcel_link' => $b->parcel_link,
            'source' => $b->source,
            'synced_at' => $b->synced_at?->toIso8601String(),
            'version' => $b->version,
            'updated_at' => $b->updated_at?->toIso8601String(),
        ], $items);
    }
}
