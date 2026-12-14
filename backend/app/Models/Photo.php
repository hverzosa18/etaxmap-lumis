<?php

namespace App\Models;

use App\Models\Concerns\BelongsToLgu;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A photo of a building or a parcel (plan Day 59). The file and its thumbnail are in object
 * storage; its position, when the camera recorded one, is read and written in SQL.
 *
 * @property int $id
 * @property int $lgu_id
 * @property string $photoable_type
 * @property int $photoable_id
 * @property string $path
 * @property string|null $thumb_path
 * @property string $original_name
 * @property string $mime
 * @property int $size
 * @property int|null $width
 * @property int|null $height
 * @property Carbon|null $taken_at
 * @property string|null $caption
 * @property string $status
 * @property int|null $user_id
 */
class Photo extends Model
{
    use BelongsToLgu;

    public const PROCESSING = 'processing';

    public const READY = 'ready';

    public const FAILED = 'failed';

    /** What photos can be of, by the name stored in photoable_type. */
    public const OWNERS = ['building' => Building::class, 'parcel' => Parcel::class];

    protected $fillable = ['lgu_id', 'photoable_type', 'photoable_id', 'path', 'thumb_path', 'original_name', 'mime', 'size', 'width', 'height', 'taken_at', 'caption', 'status', 'user_id'];

    protected $hidden = ['location'];

    protected function casts(): array
    {
        return ['taken_at' => 'datetime', 'size' => 'integer', 'width' => 'integer', 'height' => 'integer'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** The building or parcel the photo is of. */
    public function owner(): Building|Parcel|null
    {
        $class = self::OWNERS[$this->photoable_type] ?? null;

        return $class === null ? null : $class::find($this->photoable_id);
    }
}
