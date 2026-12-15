<?php

namespace App\Http\Controllers;

use App\Domain\Lgus\LguConfig;
use App\Domain\Machinery\Depreciation;
use App\Models\Building;
use App\Models\Lgu;
use App\Models\Machinery;
use App\Models\Parcel;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Machinery (plan Days 61-63): a parcel's machines, adding and correcting them, and each one's
 * depreciated value.
 */
class MachineryController extends Controller
{
    /** GET /parcels/{parcel}/machinery */
    public function index(Request $request, Parcel $parcel): JsonResponse
    {
        Gate::authorize('view', $parcel);
        $items = Machinery::with('building:id,label,kind')->where('parcel_id', $parcel->id)->orderBy('id')->get();
        $settings = self::settings($request);

        return response()->json([
            'data' => array_map(fn (Machinery $m) => self::present($m, $settings), $items->all()),
            'depreciation' => $settings,
        ]);
    }

    /** POST /parcels/{parcel}/machinery */
    public function store(Request $request, Parcel $parcel): JsonResponse
    {
        Gate::authorize('create', [Machinery::class, $parcel]);
        $data = $this->validated($request, $parcel->id, false);
        /** @var User $user */
        $user = $request->user();
        $m = Machinery::create([...self::fields($data), 'lgu_id' => $parcel->lgu_id, 'parcel_id' => $parcel->id, 'created_by' => $user->id]);

        return response()->json(['data' => self::present($m->refresh()->load('building:id,label,kind'), self::settings($request), true)], 201);
    }

    /** GET /machinery/{machinery}: with its depreciation table. */
    public function show(Request $request, Machinery $machinery): JsonResponse
    {
        Gate::authorize('view', $machinery);

        return response()->json(['data' => self::present($machinery->load('building:id,label,kind'), self::settings($request), true)]);
    }

    /** PATCH /machinery/{machinery} {version, ...} */
    public function update(Request $request, Machinery $machinery): JsonResponse
    {
        Gate::authorize('update', $machinery);
        $data = $this->validated($request, $machinery->parcel_id, true);

        $saved = DB::transaction(function () use ($machinery, $data) {
            $locked = Machinery::whereKey($machinery->id)->lockForUpdate()->firstOrFail();
            abort_if($locked->version !== (int) $data['version'], 409, 'Someone else changed this machine since you opened it. Reload it, then try again.');
            $locked->fill(self::fields($data))->save();

            return $locked;
        });

        return response()->json(['data' => self::present($saved->refresh()->load('building:id,label,kind'), self::settings($request), true)]);
    }

    /** DELETE /machinery/{machinery} */
    public function destroy(Machinery $machinery): JsonResponse
    {
        Gate::authorize('delete', $machinery);
        $machinery->delete();

        return response()->json(null, 204);
    }

    /** GET /machinery/options: the lists the machinery form chooses from. */
    public function options(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Parcel::class);
        $list = fn (array $a) => array_map(fn ($k, $v) => ['value' => $k, 'label' => $v], array_keys($a), $a);

        return response()->json(['data' => [
            'kinds' => $list(Machinery::KINDS),
            'statuses' => $list(Machinery::STATUSES),
            'conditions' => $list(Machinery::CONDITIONS),
            'depreciation' => self::settings($request),
        ]]);
    }

    /** @return array<string, mixed> */
    public static function rules(bool $updating): array
    {
        $req = $updating ? 'sometimes' : 'required';
        $opt = $updating ? 'sometimes' : 'nullable';
        $money = ['numeric', 'min:0', 'max:999999999999'];

        return [
            'version' => $updating ? ['required', 'integer'] : ['prohibited'],
            'name' => [$req, 'string', 'max:150'],
            'kind' => [$req, 'string', Rule::in(array_keys(Machinery::KINDS))],
            'building_id' => [$opt, 'nullable', 'integer'],
            'brand' => [$opt, 'nullable', 'string', 'max:100'],
            'model' => [$opt, 'nullable', 'string', 'max:100'],
            'serial_no' => [$opt, 'nullable', 'string', 'max:100'],
            'capacity' => [$opt, 'nullable', 'string', 'max:100'],
            'date_acquired' => [$opt, 'nullable', 'date', 'after_or_equal:1900-01-01', 'before_or_equal:today'],
            'date_operated' => [$opt, 'nullable', 'date', 'after_or_equal:1900-01-01', 'before_or_equal:today'],
            'acquisition_cost' => [$req, ...$money],
            'freight_cost' => [$opt, 'nullable', ...$money],
            'installation_cost' => [$opt, 'nullable', ...$money],
            'other_cost' => [$opt, 'nullable', ...$money],
            'useful_life_years' => [$opt, 'nullable', 'integer', 'min:1', 'max:100'],
            'condition' => [$opt, 'nullable', 'string', Rule::in(array_keys(Machinery::CONDITIONS))],
            'status' => [$opt, 'string', Rule::in(array_keys(Machinery::STATUSES))],
            'remarks' => [$opt, 'nullable', 'string', 'max:1000'],
        ];
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, int $parcelId, bool $updating): array
    {
        return validator($request->all(), self::rules($updating), self::messages())
            ->after(fn (Validator $v) => self::checkTogether($v, $parcelId))
            ->validate();
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        return [
            'date_acquired.before_or_equal' => 'The date acquired cannot be in the future.',
            'date_operated.before_or_equal' => 'The date first operated cannot be in the future.',
        ];
    }

    /** The building must be on the same parcel, and the machine cannot run before it was acquired. */
    public static function checkTogether(Validator $v, int $parcelId): void
    {
        if ($v->errors()->isNotEmpty()) {
            return;
        }
        $data = $v->getData();
        $building = $data['building_id'] ?? null;
        if ($building !== null && ! Building::whereKey((int) $building)->where('parcel_id', $parcelId)->exists()) {
            $v->errors()->add('building_id', 'Choose a building on this parcel.');
        }
        $acquired = $data['date_acquired'] ?? null;
        $operated = $data['date_operated'] ?? null;
        if (is_string($acquired) && is_string($operated) && strtotime($operated) < strtotime($acquired)) {
            $v->errors()->add('date_operated', 'The machine cannot have run before it was acquired.');
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function fields(array $data): array
    {
        $fields = array_intersect_key($data, array_flip([
            'name', 'kind', 'building_id', 'brand', 'model', 'serial_no', 'capacity', 'date_acquired', 'date_operated',
            'acquisition_cost', 'freight_cost', 'installation_cost', 'other_cost', 'useful_life_years', 'condition', 'status', 'remarks',
        ]));
        foreach (['freight_cost', 'installation_cost', 'other_cost'] as $cost) {
            if (array_key_exists($cost, $fields) && $fields[$cost] === null) {
                $fields[$cost] = 0;
            }
        }

        return $fields;
    }

    /** @return array{rate: float, floor: float, from_code: bool} */
    public static function settings(Request $request): array
    {
        /** @var User $user */
        $user = $request->user();

        return Depreciation::settings(LguConfig::resolve(Lgu::find($user->lgu_id)?->config));
    }

    /**
     * @param  array{rate: float, floor: float, from_code: bool}  $settings
     * @return array<string, mixed>
     */
    public static function present(Machinery $m, array $settings, bool $withSchedule = false): array
    {
        return [
            'id' => $m->id,
            'parcel_id' => $m->parcel_id,
            'building_id' => $m->building_id,
            'building' => $m->relationLoaded('building') && $m->building ? ($m->building->label ?? Building::KINDS[$m->building->kind] ?? $m->building->kind) : null,
            'name' => $m->name,
            'kind' => $m->kind,
            'brand' => $m->brand,
            'model' => $m->model,
            'serial_no' => $m->serial_no,
            'capacity' => $m->capacity,
            'date_acquired' => $m->date_acquired?->toDateString(),
            'date_operated' => $m->date_operated?->toDateString(),
            'acquisition_cost' => $m->acquisition_cost,
            'freight_cost' => $m->freight_cost,
            'installation_cost' => $m->installation_cost,
            'other_cost' => $m->other_cost,
            'useful_life_years' => $m->useful_life_years,
            'condition' => $m->condition,
            'status' => $m->status,
            'remarks' => $m->remarks,
            'valuation' => Depreciation::value($m, $settings),
            'schedule' => $withSchedule ? Depreciation::schedule($m, $settings) : null,
            'version' => $m->version,
            'updated_at' => $m->updated_at?->toIso8601String(),
        ];
    }
}
