<?php

namespace App\Http\Controllers;

use App\Enums\Permission;
use App\Enums\Role;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** What each role may do (plan Day 74), for LGU Settings → Users & roles. */
class RoleController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        abort_unless($request->user()?->lgu_id !== null, 403);

        return response()->json(['data' => [
            'roles' => array_map(fn (Role $r) => ['value' => $r->value, 'label' => $r->label(), 'description' => $r->description()], Role::cases()),
            'permissions' => array_map(fn (Permission $p) => [
                'value' => $p->value,
                'label' => $p->label(),
                'roles' => array_map(fn (Role $r) => $r->value, Permission::matrix()[$p->value]),
            ], Permission::cases()),
        ]]);
    }
}
