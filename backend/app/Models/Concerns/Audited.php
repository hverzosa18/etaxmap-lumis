<?php

namespace App\Models\Concerns;

use App\Models\Lgu;
use App\Support\Tenancy\CurrentLgu;
use OwenIt\Auditing\Auditable;

/**
 * Records who changed what and when, with before/after values and IP address
 * (owen-it/laravel-auditing). Each audit row is tagged with the LGU it belongs to, so row-level
 * security keeps every LGU's trail private. Models using this implement
 * OwenIt\Auditing\Contracts\Auditable.
 */
trait Audited
{
    use Auditable;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function transformAudit(array $data): array
    {
        $lguId = $this instanceof Lgu ? $this->getKey() : $this->getAttribute('lgu_id');
        $data['lgu_id'] = $lguId ?? app(CurrentLgu::class)->id();

        return $data;
    }
}
