<?php

namespace App\Http\Controllers;

use App\Domain\Businesses\BusinessRecords;
use App\Enums\Permission;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The BPLS integration contract (plan Day 69; docs/integrations/bpls.md):
 * POST /integrations/bpls/businesses {businesses: [...], dry_run?}. Businesses are matched by
 * bpls_id, so sending the same records again changes nothing. A batch is saved whole or not at all.
 */
class BplsSyncController extends Controller
{
    public const MAX_RECORDS = 1000;

    public function __invoke(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        // An integration key made by a System Admin, or a System Admin signed in to the app;
        // not the field app's tokens.
        $allowed = $request->bearerToken() === null || $user->currentAccessToken()->can('bpls:sync');
        abort_unless($allowed && $user->can(Permission::ManageLguSettings->value), 403, 'Use a BPLS integration key made in LGU Settings → Integrations.');
        $data = $request->validate([
            'businesses' => ['required', 'array', 'min:1', 'max:'.self::MAX_RECORDS],
            'businesses.*' => ['array'],
            'dry_run' => ['sometimes', 'boolean'],
        ], ['businesses.max' => 'Send at most '.self::MAX_RECORDS.' businesses in one request.']);

        // Rows are counted from 0, as in the request.
        $result = (new BusinessRecords((int) $user->lgu_id))->save(array_values($data['businesses']), $user->id, 'api', ! $request->boolean('dry_run'));
        $ok = $result['errors'] === [];

        return response()->json([
            'data' => [
                'received' => $result['records'],
                'created' => $result['created'],
                'updated' => $result['updated'],
                'unchanged' => $result['unchanged'],
                'saved' => $result['saved'],
                'on_parcels' => $result['on_parcels'],
                'not_on_parcels' => $result['not_on_parcels'],
                'errors' => array_map(fn ($e) => ['index' => $e['row'], 'field' => $e['field'], 'message' => $e['message']], $result['errors']),
                'more_errors' => $result['more_errors'],
            ],
        ], $ok ? 200 : 422);
    }
}
