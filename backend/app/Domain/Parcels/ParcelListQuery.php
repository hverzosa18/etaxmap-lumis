<?php

namespace App\Domain\Parcels;

use App\Models\Parcel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

/**
 * The parcel list's filters, shared by the Parcels page and exports (plan Day 46), so an export
 * holds exactly the parcels the list shows.
 *
 * filter[barangay_id], filter[classification] ('none' for not classified), filter[assessment_status],
 * filter[tax_status] (only for those who may see it), filter[owner_id], filter[pin] (prefix),
 * filter[has_pin], filter[has_geometry], filter[import] and filter[q] (PIN, lot, title or owner
 * name). Retired parcels are left out; filter[retired]=true lists only those.
 */
class ParcelListQuery
{
    /** The filter names an export may store. */
    public const FILTERS = ['barangay_id', 'classification', 'assessment_status', 'tax_status', 'owner_id', 'pin', 'has_pin', 'retired', 'import', 'has_geometry', 'q'];

    /**
     * @param  array<string, mixed>|null  $filters  given for a job; null reads the current request
     * @return QueryBuilder<Parcel>
     */
    public static function build(bool $withTax, ?array $filters = null): QueryBuilder
    {
        $request = $filters === null ? request() : new Request(['filter' => $filters]);
        $retired = filter_var($request->input('filter.retired'), FILTER_VALIDATE_BOOLEAN);
        $base = Parcel::query()
            ->when($retired, fn (Builder $q) => $q->whereNotNull('retired_at'), fn (Builder $q) => $q->whereNull('retired_at'));

        return QueryBuilder::for($base, $request)->allowedFilters(...self::filters($withTax));
    }

    /** @return list<AllowedFilter> */
    public static function filters(bool $withTax): array
    {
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
            // Handled in build(): retired parcels are left out unless asked for.
            AllowedFilter::callback('retired', fn () => null),
            // Parcels created by one data import (plan Week 8).
            AllowedFilter::callback('import', fn (Builder $q, $value) => $q->where('source_ref', 'like', 'import:'.(int) $value.':%')),
            AllowedFilter::callback('has_geometry', fn (Builder $q, $value) => filter_var($value, FILTER_VALIDATE_BOOLEAN)
                ? $q->whereNotNull('geom') : $q->whereNull('geom')),
            AllowedFilter::callback('q', function (Builder $q, $value) {
                $term = mb_strtolower(trim((string) $value));
                $like = '%'.addcslashes($term, '%_\\').'%';
                // PIN prefix, lot or title number, or owner name, found with their indexes despite
                // row-level security (migration 2026_12_29_000200), in the current LGU only.
                $q->whereIn('parcels.id', fn ($s) => $s->selectRaw(
                    'app_parcel_ids_matching(app_current_lgu_id(), ?, ?)',
                    [addcslashes($term, '%_\\').'%', $like],
                ));
            }),
        ];
        if ($withTax) {
            $filters[] = AllowedFilter::exact('tax_status');
        }

        return $filters;
    }
}
