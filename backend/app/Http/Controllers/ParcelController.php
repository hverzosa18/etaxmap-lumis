<?php

namespace App\Http\Controllers;

use App\Domain\Lgus\LguConfig;
use App\Http\Requests\SaveParcelRequest;
use App\Http\Resources\ParcelResource;
use App\Models\Parcel;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

/**
 * Parcels of the signed-in user's LGU (plan Day 18). Lists use cursor pagination, newest
 * change first, so paging stays fast and stable while others edit.
 */
class ParcelController extends Controller
{
    /**
     * Parcels, filtered with filter[barangay_id], filter[classification], filter[assessment_status],
     * filter[tax_status], filter[owner_id], filter[has_geometry], filter[has_pin], filter[pin]
     * (prefix) and filter[q] (PIN, lot, title or owner name). Parcels retired by a split or merge
     * are left out; filter[retired]=true lists only those.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', Parcel::class);
        $request->validate(['per_page' => ['nullable', 'integer', 'min:1', 'max:200']]);

        $filters = [
            AllowedFilter::exact('barangay_id'),
            // filter[classification]=none finds parcels not classified yet (e.g. imported ones).
            AllowedFilter::callback('classification', fn (Builder $q, $value) => $value === 'none'
                ? $q->whereNull('classification') : $q->where('classification', $value)),
            AllowedFilter::exact('assessment_status'),
            AllowedFilter::exact('owner_id'),
            AllowedFilter::beginsWith('pin'),
            AllowedFilter::callback('has_pin', fn (Builder $q, $value) => filter_var($value, FILTER_VALIDATE_BOOLEAN)
                ? $q->whereNotNull('pin') : $q->whereNull('pin')),
            // Handled below: retired parcels are left out unless asked for.
            AllowedFilter::callback('retired', fn () => null),
            // Parcels created by one data import (plan Week 8).
            AllowedFilter::callback('import', fn (Builder $q, $value) => $q->where('source_ref', 'like', 'import:'.(int) $value.':%')),
            AllowedFilter::callback('has_geometry', fn (Builder $q, $value) => filter_var($value, FILTER_VALIDATE_BOOLEAN)
                ? $q->whereNotNull('geom') : $q->whereNull('geom')),
            AllowedFilter::callback('q', function (Builder $q, $value) {
                $term = mb_strtolower(trim((string) $value));
                $like = '%'.addcslashes($term, '%_\\').'%';
                $q->where(fn (Builder $w) => $w
                    ->where('pin', 'like', addcslashes($term, '%_\\').'%')
                    ->orWhereRaw('lower(lot_no) like ?', [$like])
                    ->orWhereRaw('lower(title_no) like ?', [$like])
                    ->orWhereHas('owner', fn (Builder $o) => $o->whereRaw('lower(name) like ?', [$like])));
            }),
        ];
        if (Gate::allows('viewTaxStatus', Parcel::class)) {
            $filters[] = AllowedFilter::exact('tax_status');
        }

        $retired = filter_var($request->input('filter.retired'), FILTER_VALIDATE_BOOLEAN);
        $base = Parcel::query()->with(['owner:id,name', 'barangay:id,name'])
            ->when($retired, fn (Builder $q) => $q->whereNotNull('retired_at'), fn (Builder $q) => $q->whereNull('retired_at'));

        $parcels = QueryBuilder::for($base)
            ->allowedFilters(...$filters)
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->cursorPaginate((int) $request->query('per_page', 50))
            ->withQueryString();

        return ParcelResource::collection($parcels);
    }

    public function show(Parcel $parcel): ParcelResource
    {
        Gate::authorize('view', $parcel);

        return $this->resource($parcel);
    }

    /** Finds a parcel by PIN, typed with or without separators. */
    public function byPin(Request $request, string $pin): ParcelResource
    {
        Gate::authorize('viewAny', Parcel::class);
        /** @var User $user */
        $user = $request->user();
        $formatted = LguConfig::formatPin($pin, LguConfig::resolve($user->lgu?->config));
        abort_if($formatted === null, 404, 'No parcel has this PIN.');

        $parcel = Parcel::where('pin', $formatted)->first();
        abort_if($parcel === null, 404, 'No parcel has this PIN.');
        Gate::authorize('view', $parcel);

        return $this->resource($parcel);
    }

    public function store(SaveParcelRequest $request): JsonResponse
    {
        $parcel = $this->persist(fn () => Parcel::create($request->parcelData()));

        return $this->resource($parcel, $request->geometryRepairReason)->response()->setStatusCode(201);
    }

    /** Saves changes if nobody else changed the parcel since the client loaded it (version). */
    public function update(SaveParcelRequest $request, Parcel $parcel): ParcelResource
    {
        $parcel = $this->persist(function () use ($request, $parcel) {
            $locked = Parcel::whereKey($parcel->id)->lockForUpdate()->firstOrFail();
            if ($locked->version !== (int) $request->input('version')) {
                abort(409, 'Someone else changed this parcel since you opened it. Reload it to see their changes, then make yours again.');
            }
            $locked->fill($request->parcelData())->save();

            return $locked;
        });

        return $this->resource($parcel, $request->geometryRepairReason);
    }

    public function destroy(Parcel $parcel): JsonResponse
    {
        Gate::authorize('delete', $parcel);
        $parcel->delete();

        return response()->json(null, 204);
    }

    /**
     * Runs a save in a transaction and turns database refusals into validation messages.
     *
     * @param  callable(): Parcel  $save
     */
    private function persist(callable $save): Parcel
    {
        try {
            $parcel = DB::transaction(fn (): Parcel => $save());
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['pin' => 'Another parcel already has this PIN.']);
        } catch (QueryException $e) {
            if (($e->errorInfo[0] ?? null) === '22023') {
                throw ValidationException::withMessages(['geometry' => 'The parcel shape has no area.']);
            }
            throw $e;
        }

        // The database sets the area and may have repaired the shape.
        return $parcel->refresh();
    }

    private function resource(Parcel $parcel, ?string $repairReason = null): ParcelResource
    {
        $resource = new ParcelResource($parcel->loadMissing(['owner:id,name', 'barangay:id,name', 'parents:parcels.id,parcels.pin', 'children:parcels.id,parcels.pin']));
        $resource->withGeometry = true;

        return $resource->additional(['meta' => [
            'geometry_repaired' => $repairReason !== null,
            'geometry_repair_reason' => $repairReason,
        ]]);
    }
}
