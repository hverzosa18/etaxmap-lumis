<?php

namespace App\Models;

use App\Models\Concerns\BelongsToLgu;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An uploaded file being imported (plan Week 8).
 *
 * @property string $kind
 * @property string $format
 * @property string $status
 * @property list<array{name: string, rows: int, shapes: int}> $layers
 * @property list<array{name: string, samples: list<string>}> $columns
 * @property array<string, string> $mapping
 * @property array<string, mixed> $options
 * @property array<string, int> $counts
 * @property Carbon|null $validated_at
 * @property Carbon|null $committed_at
 */
class ParcelImport extends Model
{
    use BelongsToLgu;

    public const PARCELS = 'parcels';

    public const ATTRIBUTES = 'attributes';

    public const UPLOADED = 'uploaded';

    public const READING = 'reading';

    public const MAPPING = 'mapping';

    public const VALIDATING = 'validating';

    public const VALIDATED = 'validated';

    public const COMMITTING = 'committing';

    public const COMMITTED = 'committed';

    public const FAILED = 'failed';

    /** Statuses in which a background job is working on the import. */
    public const RUNNING = [self::UPLOADED, self::READING, self::VALIDATING, self::COMMITTING];

    protected $fillable = [
        'lgu_id', 'user_id', 'kind', 'format', 'original_name', 'path', 'source_srs', 'detected_srs', 'status', 'error',
        'progress', 'progress_total', 'layers', 'columns', 'mapping', 'options', 'counts', 'row_count', 'validated_at', 'committed_at',
    ];

    protected function casts(): array
    {
        return [
            'layers' => 'array',
            'columns' => 'array',
            'mapping' => 'array',
            'options' => 'array',
            'counts' => 'array',
            'validated_at' => 'datetime',
            'committed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isRunning(): bool
    {
        return in_array($this->status, self::RUNNING, true);
    }

    /** Where parcels created by this import point back to it (parcels.source_ref). */
    public function sourcePrefix(): string
    {
        return "import:{$this->id}:";
    }
}
