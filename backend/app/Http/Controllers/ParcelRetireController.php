<?php

namespace App\Http\Controllers;

use App\Domain\Gis\OverlapChecker;
use App\Domain\Lgus\LguConfig;
use App\Domain\Parcels\Retirement;
use App\Http\Requests\SaveParcelRequest;
use App\Http\Resources\ParcelResource;
use App\Models\Parcel;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Retiring a parcel on its own, e.g. a duplicate, one recorded in error, or land taken by a road
 * (Assessors). Like a parcel replaced by a split or merge, it leaves the map but keeps its record,
 * history and PIN, and its PIN is never given out again. A retirement can be undone.
 */
class ParcelRetireController extends Controller
{
    /** POST /parcels/{parcel}/retire {version, reason} */
    public function retire(Request $request, Parcel $parcel): ParcelResource
    {
        Gate::authorize('view', $parcel);
        abort_if($parcel->isRetired(), 422, Retirement::name($parcel).' is already retired.');
        Gate::authorize('retire', $parcel);
        $data = $request->validate([
            'version' => ['required', 'integer'],
            'reason' => ['required', 'string', 'min:3', 'max:200'],
        ], ['reason.required' => 'Say why the parcel is retired, e.g. "Duplicate of 116-01-003-02-064".']);

        /** @var User $user */
        $user = $request->user();
        $retired = DB::transaction(function () use ($parcel, $data, $user) {
            $locked = Parcel::whereKey($parcel->id)->lockForUpdate()->firstOrFail();
            abort_if($locked->version !== (int) $data['version'], 409, 'Someone else changed '.Retirement::name($locked).' since you opened it. Reload it, then try again.');
            $locked->forceFill(['retired_at' => now(), 'retired_reason' => trim($data['reason']), 'retired_by' => $user->id])->save();

            return $locked;
        });

        return $this->resource($retired);
    }

    /**
     * POST /parcels/{parcel}/restore {version, accept_overlaps?}: undoes a retirement. A parcel
     * replaced by a split or merge cannot come back this way. If its shape now overlaps active
     * parcels, nothing changes until the user confirms (accept_overlaps).
     */
    public function restore(Request $request, Parcel $parcel): JsonResponse|ParcelResource
    {
        Gate::authorize('view', $parcel);
        abort_unless($parcel->isRetired(), 422, Retirement::name($parcel).' is not retired.');
        abort_if(DB::table('parcel_lineage')->where('parent_id', $parcel->id)->exists(), 422,
            Retirement::name($parcel).' was replaced by a split or merge, so it cannot be restored.');
        Gate::authorize('retire', $parcel);
        $data = $request->validate(['version' => ['required', 'integer'], 'accept_overlaps' => ['sometimes', 'boolean']]);

        if ($parcel->geom !== null && ! ($data['accept_overlaps'] ?? false)) {
            /** @var User $user */
            $user = $request->user();
            $tolerance = SaveParcelRequest::overlapTolerance(LguConfig::resolve($user->lgu?->config));
            $geometry = (array) json_decode((string) DB::scalar('select ST_AsGeoJSON(geom) from parcels where id = ?', [$parcel->id]), true);
            $overlaps = OverlapChecker::find($parcel->lgu_id, $geometry, $parcel->id, $tolerance);
            if ($overlaps !== []) {
                $message = sprintf('Since it was retired, %d active %s been drawn over its shape (most: %s m² with %s). Restore it anyway, or fix the shapes first.',
                    count($overlaps), count($overlaps) === 1 ? 'parcel has' : 'parcels have', number_format($overlaps[0]['overlap_sqm'], 1), $overlaps[0]['pin'] ?? 'a parcel without a PIN');

                return response()->json(['message' => $message, 'errors' => ['geometry' => [$message]], 'overlaps' => OverlapChecker::featureCollection($overlaps)], 422);
            }
        }

        $restored = DB::transaction(function () use ($parcel, $data) {
            $locked = Parcel::whereKey($parcel->id)->lockForUpdate()->firstOrFail();
            abort_if($locked->version !== (int) $data['version'], 409, 'Someone else changed '.Retirement::name($locked).' since you opened it. Reload it, then try again.');
            $locked->forceFill(['retired_at' => null, 'retired_reason' => null, 'retired_by' => null])->save();

            return $locked;
        });

        return $this->resource($restored);
    }

    private function resource(Parcel $parcel): ParcelResource
    {
        $resource = new ParcelResource($parcel->refresh()->load(['owner:id,name', 'barangay:id,name', 'parents:parcels.id,parcels.pin', 'children:parcels.id,parcels.pin', 'retiredBy:id,name']));
        $resource->withGeometry = true;

        return $resource;
    }
}
