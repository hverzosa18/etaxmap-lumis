<?php

namespace App\Models;

use App\Models\Concerns\BelongsToLgu;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One polygon from an uploaded boundary file, waiting to be matched to a barangay. */
class BoundaryImportFeature extends Model
{
    use BelongsToLgu;

    public $timestamps = false;

    protected $fillable = ['lgu_id', 'boundary_import_id', 'label', 'properties', 'barangay_id', 'match_method', 'area_sqm'];

    protected function casts(): array
    {
        return ['properties' => 'array', 'area_sqm' => 'float'];
    }

    /** @return BelongsTo<BoundaryImport, $this> */
    public function boundaryImport(): BelongsTo
    {
        return $this->belongsTo(BoundaryImport::class);
    }

    /** @return BelongsTo<Barangay, $this> */
    public function barangay(): BelongsTo
    {
        return $this->belongsTo(Barangay::class);
    }
}
