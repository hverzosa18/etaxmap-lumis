<?php

namespace App\Jobs\Middleware;

use App\Models\Lgu;
use App\Support\Tenancy\CurrentLgu;
use App\Support\Tenancy\RowLevelSecurity;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Runs a queued job for one LGU, like ResolveLgu does for a request (ADR 0001): the
 * BelongsToLgu scope, spatie team, and row-level security as the app role. Whatever was set
 * before (e.g. a request running the job synchronously) is restored afterwards.
 */
class ActAsLgu
{
    public function __construct(private int $lguId) {}

    public function handle(object $job, Closure $next): mixed
    {
        $current = app(CurrentLgu::class);
        $before = [
            'lgu' => $current->get(),
            'team' => getPermissionsTeamId(),
            'db' => DB::selectOne("select current_user as role, session_user as login, current_setting('app.lgu_id', true) as lgu, current_setting('app.rls_bypass', true) as bypass"),
        ];

        $current->set(Lgu::findOrFail($this->lguId));
        setPermissionsTeamId($this->lguId);
        RowLevelSecurity::actAs($this->lguId, bypass: false);

        try {
            return $next($job);
        } finally {
            if ($before['db']->role !== $before['db']->login) {
                RowLevelSecurity::actAs($before['db']->lgu === '' || $before['db']->lgu === null ? null : (int) $before['db']->lgu, $before['db']->bypass === 'on');
            } else {
                RowLevelSecurity::reset();
            }
            $current->set($before['lgu']);
            setPermissionsTeamId($before['team']);
        }
    }
}
