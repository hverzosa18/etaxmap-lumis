<?php

namespace App\Models;

use App\Models\Concerns\BelongsToLgu;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A georeferenced cadastral scan shown on the Tax Map as tiles (plan Day 48).
 *
 * @property string $name
 * @property string $original_name
 * @property string $path
 * @property string|null $source_srs
 * @property string $status
 * @property string|null $error
 * @property list<float>|null $bounds
 * @property int|null $min_zoom
 * @property int|null $max_zoom
 * @property int $tile_count
 */
class MapScan extends Model
{
    use BelongsToLgu;

    public const UPLOADED = 'uploaded';

    public const PROCESSING = 'processing';

    public const READY = 'ready';

    public const FAILED = 'failed';

    /** File extensions accepted: a GeoTIFF, or a zip with an image and its world file. */
    public const EXTENSIONS = ['tif', 'tiff', 'zip'];

    protected $fillable = ['lgu_id', 'user_id', 'name', 'original_name', 'path', 'source_srs', 'status', 'error', 'bounds', 'min_zoom', 'max_zoom', 'tile_count'];

    protected function casts(): array
    {
        return ['bounds' => 'array', 'min_zoom' => 'integer', 'max_zoom' => 'integer', 'tile_count' => 'integer'];
    }

    /** Where the tiles live in object storage: {prefix}/{z}/{x}/{y}.png. */
    public function tilePrefix(): string
    {
        return "lgus/{$this->lgu_id}/scans/{$this->id}";
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
