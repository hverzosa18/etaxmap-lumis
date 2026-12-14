<?php

namespace App\Models;

use App\Models\Concerns\BelongsToLgu;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The filtered parcel list written to a file (plan Day 46).
 *
 * @property int $user_id
 * @property string $format
 * @property array<string, mixed> $filters
 * @property bool $with_tax
 * @property string $status
 * @property string|null $error
 * @property int $row_count
 * @property string|null $file_name
 * @property string|null $path
 * @property int $size
 */
class ParcelExport extends Model
{
    use BelongsToLgu;

    public const QUEUED = 'queued';

    public const RUNNING = 'running';

    public const READY = 'ready';

    public const FAILED = 'failed';

    /** Days a finished export is kept before exports:prune removes it. */
    public const KEEP_DAYS = 7;

    /** Format => [label, extension, MIME type]. */
    public const FORMATS = [
        'geojson' => ['GeoJSON', 'geojson', 'application/geo+json'],
        'shapefile' => ['Shapefile (zip)', 'zip', 'application/zip'],
        'kml' => ['KML (Google Earth)', 'kml', 'application/vnd.google-earth.kml+xml'],
        'csv' => ['CSV (details, no shapes)', 'csv', 'text/csv'],
        'xlsx' => ['Excel (details, no shapes)', 'xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
    ];

    protected $fillable = ['lgu_id', 'user_id', 'format', 'filters', 'with_tax', 'status', 'error', 'row_count', 'file_name', 'path', 'size'];

    protected function casts(): array
    {
        return ['filters' => 'array', 'with_tax' => 'boolean', 'row_count' => 'integer', 'size' => 'integer'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
