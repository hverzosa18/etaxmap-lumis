<?php

namespace App\Models;

use App\Models\Concerns\BelongsToLgu;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property Carbon|null $saved_at
 */
class BoundaryImport extends Model
{
    use BelongsToLgu;

    public const UPLOADED = 'uploaded';

    public const PROCESSING = 'processing';

    public const READY = 'ready';

    public const FAILED = 'failed';

    public const SAVED = 'saved';

    protected $fillable = ['lgu_id', 'user_id', 'original_name', 'path', 'source_srs', 'status', 'error', 'feature_count', 'skipped_count', 'saved_at'];

    protected function casts(): array
    {
        return ['saved_at' => 'datetime'];
    }

    /** @return HasMany<BoundaryImportFeature, $this> */
    public function features(): HasMany
    {
        return $this->hasMany(BoundaryImportFeature::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
