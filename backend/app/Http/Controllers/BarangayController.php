<?php

namespace App\Http\Controllers;

use App\Models\Barangay;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Barangays of the signed-in user's LGU. A super admin has no LGU of their own and gets an
 * empty list until LGU switching exists.
 */
class BarangayController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Barangay::class);

        /** @var User $user */
        $user = $request->user();

        if ($user->lgu === null) {
            return response()->json(['data' => []]);
        }

        $barangays = $user->lgu->barangays()
            ->orderBy('name')
            ->selectRaw('id, name, psgc_code, correspondence_code, boundary is not null as has_boundary')
            ->get()
            ->map(fn ($b) => [
                'id' => $b->id,
                'name' => $b->name,
                'psgc_code' => $b->psgc_code,
                'correspondence_code' => $b->correspondence_code,
                'has_boundary' => (bool) $b->getAttribute('has_boundary'),
                // Inventory counts are filled in once parcels exist (plan Day 73).
                'parcels' => 0,
                'parcels_without_pin' => 0,
                'parcels_without_geometry' => 0,
                'buildings' => 0,
            ]);

        return response()->json(['data' => $barangays]);
    }
}
