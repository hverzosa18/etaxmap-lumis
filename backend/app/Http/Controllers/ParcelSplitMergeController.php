<?php

namespace App\Http\Controllers;

use App\Domain\Parcels\ParcelMerger;
use App\Domain\Parcels\ParcelSplitter;
use App\Domain\Parcels\Retirement;
use App\Http\Resources\ParcelResource;
use App\Models\Parcel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Subdivision and consolidation (plan Days 36-37). With preview=true nothing is saved and the
 * resulting shapes come back, so the map can show them before the user confirms.
 */
class ParcelSplitMergeController extends Controller
{
    /** POST /parcels/{parcel}/split {line: GeoJSON LineString|MultiLineString, version, preview?} */
    public function split(Request $request, Parcel $parcel): JsonResponse
    {
        Gate::authorize('view', $parcel);
        abort_if($parcel->isRetired(), 422, Retirement::name($parcel).' was already replaced by a split or merge.');
        Gate::authorize('split', $parcel);
        $data = $request->validate([
            'version' => ['required', 'integer'],
            'preview' => ['sometimes', 'boolean'],
            'line' => ['required', 'array'],
            'line.type' => ['required', Rule::in(['LineString', 'MultiLineString'])],
            'line.coordinates' => ['required', 'array', 'min:1', 'max:50'],
        ], ['line.type.in' => 'Send the cut as a line.']);
        self::checkLine($data['line']);

        if ($request->boolean('preview')) {
            Retirement::check($parcel, (int) $data['version']);
            $pieces = ParcelSplitter::pieces($parcel, $data['line']);

            return response()->json(['data' => ['pieces' => $pieces, 'valid' => count($pieces) >= 2]]);
        }

        $children = ParcelSplitter::split($parcel, $data['line'], (int) $data['version'], $request->user()?->id);

        return response()->json(['data' => array_map(fn (Parcel $c) => self::brief($c), $children)], 201);
    }

    /** POST /parcels/merge {parcels: [{id, version}], preview?} */
    public function merge(Request $request): JsonResponse
    {
        $data = $request->validate([
            'preview' => ['sometimes', 'boolean'],
            'parcels' => ['required', 'array', 'min:2', 'max:'.ParcelMerger::MAX_PARCELS],
            'parcels.*.id' => ['required', 'integer', 'distinct'],
            'parcels.*.version' => ['required', 'integer'],
        ], [
            'parcels.min' => 'Choose at least two parcels to merge.',
            'parcels.max' => 'Merge at most '.ParcelMerger::MAX_PARCELS.' parcels at a time.',
        ]);
        $versions = array_column($data['parcels'], 'version', 'id');
        $parcels = Parcel::whereKey(array_keys($versions))->get();
        abort_if($parcels->count() !== count($versions), 404, 'One of the parcels was not found.');
        Gate::authorize('create', Parcel::class);
        foreach ($parcels as $parcel) {
            abort_if($parcel->isRetired(), 422, Retirement::name($parcel).' was already replaced by a split or merge.');
            Gate::authorize('updateGeometry', $parcel);
        }

        if ($request->boolean('preview')) {
            foreach ($parcels as $parcel) {
                Retirement::check($parcel, (int) $versions[$parcel->id]);
            }

            return response()->json(['data' => ParcelMerger::preview($parcels->all())]);
        }

        $child = ParcelMerger::merge($versions, $request->user()?->id);

        return response()->json(['data' => self::brief($child)], 201);
    }

    /**
     * A new parcel with its shape, for the map.
     *
     * @return array<string, mixed>
     */
    private static function brief(Parcel $parcel): array
    {
        $resource = new ParcelResource($parcel->load(['barangay:id,name', 'owner:id,name']));
        $resource->withGeometry = true;

        return $resource->resolve();
    }

    /** @param  array<string, mixed>  $line */
    private static function checkLine(array $line): void
    {
        $lines = $line['type'] === 'LineString' ? [$line['coordinates']] : $line['coordinates'];
        foreach ($lines as $points) {
            if (! is_array($points) || count($points) < 2 || count($points) > 500) {
                throw ValidationException::withMessages(['line' => 'Each cut line needs at least two points.']);
            }
            foreach ($points as $p) {
                if (! is_array($p) || count($p) < 2 || ! is_numeric($p[0]) || ! is_numeric($p[1])
                    || $p[0] < 114 || $p[0] > 127.5 || $p[1] < 4 || $p[1] > 22) {
                    throw ValidationException::withMessages(['line' => 'The line must be in longitude, latitude (WGS 84) inside the Philippines.']);
                }
            }
        }
    }
}
