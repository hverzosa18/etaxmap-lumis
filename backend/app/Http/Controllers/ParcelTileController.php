<?php

namespace App\Http\Controllers;

use App\Domain\Gis\ParcelTiles;
use App\Models\Parcel;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * Parcel vector tiles, /api/tiles/parcels/{z}/{x}/{y}.mvt (plan Day 49), for the tax map when too
 * many parcels are in view to send as GeoJSON. Answers 304 when the browser's copy is current.
 */
class ParcelTileController extends Controller
{
    public function __invoke(Request $request, int $z, int $x, int $y): Response
    {
        Gate::authorize('viewAny', Parcel::class);
        abort_if($z < ParcelTiles::MIN_ZOOM || $z > 22 || $x < 0 || $y < 0 || $x >= 2 ** $z || $y >= 2 ** $z, 404);
        /** @var User $user */
        $user = $request->user();
        $withTax = Gate::allows('viewTaxStatus', Parcel::class);
        $etag = '"'.md5(ParcelTiles::key((int) $user->lgu_id, $withTax, $z, $x, $y)).'"';
        $headers = ['Content-Type' => 'application/vnd.mapbox-vector-tile', 'Cache-Control' => 'private, no-cache', 'ETag' => $etag];
        if ($request->header('If-None-Match') === $etag) {
            return response('', 304, $headers);
        }

        return response(ParcelTiles::tile((int) $user->lgu_id, $withTax, $z, $x, $y), 200, $headers);
    }
}
