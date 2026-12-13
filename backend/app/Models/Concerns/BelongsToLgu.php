<?php

namespace App\Models\Concerns;

use App\Models\Lgu;
use App\Support\Tenancy\CurrentLgu;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * For models whose rows belong to one LGU. When a request acts for an LGU, queries only see
 * that LGU's rows and new rows get its lgu_id. Postgres row-level security enforces the same
 * rule underneath, in case a query skips the scope.
 *
 * @mixin Model
 */
trait BelongsToLgu
{
    public static function bootBelongsToLgu(): void
    {
        static::addGlobalScope('lgu', function (Builder $query) {
            $lguId = app(CurrentLgu::class)->id();
            if ($lguId !== null) {
                $query->where($query->qualifyColumn('lgu_id'), $lguId);
            }
        });

        static::creating(function (Model $model) {
            $lguId = app(CurrentLgu::class)->id();
            if ($lguId !== null && $model->getAttribute('lgu_id') === null) {
                $model->setAttribute('lgu_id', $lguId);
            }
        });
    }

    /** @return BelongsTo<Lgu, $this> */
    public function lgu(): BelongsTo
    {
        return $this->belongsTo(Lgu::class);
    }
}
