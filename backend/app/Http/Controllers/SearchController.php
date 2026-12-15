<?php

namespace App\Http\Controllers;

use App\Domain\Lgus\LguConfig;
use App\Enums\Permission;
use App\Models\Building;
use App\Models\Business;
use App\Models\Owner;
use App\Models\Parcel;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * One search across parcels, owners, buildings and businesses (plan Day 72): GET /search?q=.
 *
 * Parcels are found by PIN (with or without dashes), lot, title or owner name; owners by name or
 * TIN; buildings by label; businesses by name, owner, BPLS ID or TIN. Names are matched by their
 * letters (pg_trgm), so a part of a name or a small misspelling still finds them, best first.
 */
class SearchController extends Controller
{
    private const SHOW = 8;

    public function __invoke(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->lgu_id !== null && $user->can(Permission::ViewParcels->value), 403);
        $data = $request->validate(['q' => ['required', 'string', 'min:2', 'max:100'], 'limit' => ['nullable', 'integer', 'min:1', 'max:50']]);
        $limit = (int) ($data['limit'] ?? self::SHOW);
        $term = mb_strtolower(trim(preg_replace('/\s+/', ' ', $data['q']) ?? ''));
        $like = '%'.addcslashes($term, '%_\\').'%';

        // A PIN typed without dashes is matched in the LGU's PIN format.
        $prefix = addcslashes($term, '%_\\');
        if (preg_match('/^\d{4,}$/', $term)) {
            $prefix = self::partialPin($term, LguConfig::resolve($user->lgu?->config));
        }
        $parcelIds = array_map(fn ($r) => (int) $r->id, DB::select(
            'select id from app_parcel_ids_matching(?, ?, ?) as m(id) limit 51', [$user->lgu_id, $prefix.'%', $like],
        ));
        $parcels = Parcel::with(['owner:id,name', 'barangay:id,name'])->whereIn('id', $parcelIds)
            ->orderByRaw('retired_at is not null')->orderBy('pin')->limit($limit)->get();

        $hits = collect(DB::select('select kind, id, score from app_search_ids(?, ?, ?)', [$user->lgu_id, $like, $term]))->groupBy('kind');
        $ids = fn (string $kind) => $hits->get($kind, collect())->pluck('id')->map(fn ($id) => (int) $id)->all();
        $ordered = fn (string $kind) => array_flip($ids($kind));

        $ownerOrder = $ordered('owner');
        $owners = Owner::withCount(['parcels' => fn ($q) => $q->whereNull('retired_at')])->whereIn('id', $ids('owner'))->get()
            ->sortBy(fn (Owner $o) => $ownerOrder[$o->id])->take($limit)->values();
        $buildingOrder = $ordered('building');
        $buildings = Building::with('parcel:id,pin')->whereIn('id', $ids('building'))->get()
            ->sortBy(fn (Building $b) => $buildingOrder[$b->id])->take($limit)->values();
        $businessOrder = $ordered('business');
        $businesses = Business::with('parcel:id,pin')->whereIn('id', $ids('business'))->get()
            ->sortBy(fn (Business $b) => $businessOrder[$b->id])->take($limit)->values();

        $total = fn (int $n) => ['count' => min($n, 50), 'more' => $n > 50];

        return response()->json(['data' => [
            'q' => $data['q'],
            'parcels' => [...$total(count($parcelIds)), 'items' => $parcels->map(fn (Parcel $p) => [
                'id' => $p->id, 'pin' => $p->pin, 'lot_no' => $p->lot_no, 'block_no' => $p->block_no, 'title_no' => $p->title_no,
                'owner' => $p->owner?->name, 'barangay' => $p->barangay?->name, 'retired' => $p->retired_at !== null,
            ])],
            'owners' => [...$total(count($ids('owner'))), 'items' => $owners->map(fn (Owner $o) => [
                'id' => $o->id, 'name' => $o->name, 'tin' => $o->tin, 'parcels' => (int) $o->getAttribute('parcels_count'),
            ])],
            'buildings' => [...$total(count($ids('building'))), 'items' => $buildings->map(fn (Building $b) => [
                'id' => $b->id, 'label' => $b->label, 'kind' => $b->kind, 'parcel_id' => $b->parcel_id, 'pin' => $b->parcel?->pin,
            ])],
            'businesses' => [...$total(count($ids('business'))), 'items' => $businesses->map(fn (Business $b) => [
                'id' => $b->id, 'name' => $b->name, 'owner_name' => $b->owner_name, 'bpls_id' => $b->bpls_id, 'address' => $b->address,
                'permit_status' => $b->permit_status, 'parcel_id' => $b->parcel_id, 'pin' => $b->parcel?->pin,
            ])],
        ]]);
    }

    /**
     * The start of a PIN typed as digits only, in the LGU's format: 116020 becomes 116-02-0.
     *
     * @param  array<string, mixed>  $config  resolved config
     */
    public static function partialPin(string $digits, array $config): string
    {
        /** @var list<array{length: int|string}> $segments */
        $segments = $config['pin_format']['segments'];
        $parts = [];
        foreach ($segments as $segment) {
            if ($digits === '') {
                break;
            }
            $parts[] = substr($digits, 0, (int) $segment['length']);
            $digits = substr($digits, (int) $segment['length']);
        }

        return implode((string) $config['pin_format']['separator'], $parts).$digits;
    }
}
