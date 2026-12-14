<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use App\Models\Concerns\BelongsToLgu;
use Clickbar\Magellan\Data\Geometries\MultiPolygon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use OwenIt\Auditing\Contracts\Auditable;

/**
 * A tax map section (index map division) inside a barangay (plan Day 39). Parcels refer to it
 * by barangay and number (parcels.section); the number is part of the PIN.
 */
class Section extends Model implements Auditable
{
    use Audited, BelongsToLgu;

    protected $fillable = ['lgu_id', 'barangay_id', 'number', 'name', 'boundary', 'boundary_source'];

    /** @var list<string> */
    protected array $auditExclude = ['boundary'];

    protected function casts(): array
    {
        return ['number' => 'integer', 'boundary' => MultiPolygon::class];
    }

    /** @return BelongsTo<Barangay, $this> */
    public function barangay(): BelongsTo
    {
        return $this->belongsTo(Barangay::class);
    }
}
