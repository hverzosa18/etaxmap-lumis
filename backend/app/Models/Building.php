<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use App\Models\Concerns\BelongsToLgu;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use OwenIt\Auditing\Contracts\Auditable;

/**
 * A building on a parcel (plan Day 56). Its shape, a footprint or a point, is read and written
 * in SQL (App\Domain\Buildings\BuildingShapes); the footprint area stands for it in the audit log.
 *
 * @property int $id
 * @property int $lgu_id
 * @property int $parcel_id
 * @property string|null $label
 * @property string $kind
 * @property int|null $floors
 * @property float|null $floor_area_sqm
 * @property int|null $year_built
 * @property string|null $structure
 * @property string|null $condition
 * @property string|null $remarks
 * @property float|null $footprint_area_sqm
 * @property int $version
 * @property int|null $created_by
 */
class Building extends Model implements Auditable
{
    use Audited, BelongsToLgu;

    public const KINDS = [
        'residential' => 'Residential',
        'commercial' => 'Commercial',
        'industrial' => 'Industrial',
        'institutional' => 'Institutional',
        'agricultural' => 'Agricultural',
        'mixed_use' => 'Mixed use',
        'accessory' => 'Accessory (garage, shed)',
        'other' => 'Other',
    ];

    public const STRUCTURES = [
        'concrete' => 'Reinforced concrete',
        'steel' => 'Steel',
        'mixed' => 'Mixed (concrete and wood)',
        'wood' => 'Wood',
        'light' => 'Light materials',
    ];

    public const CONDITIONS = ['good' => 'Good', 'fair' => 'Fair', 'poor' => 'Poor', 'dilapidated' => 'Dilapidated'];

    protected $fillable = ['lgu_id', 'parcel_id', 'label', 'kind', 'floors', 'floor_area_sqm', 'year_built', 'structure', 'condition', 'remarks', 'created_by'];

    /** The shape is never loaded into the model; it is read as GeoJSON in SQL. */
    protected $hidden = ['geom'];

    /** @var list<string> */
    protected array $auditExclude = ['geom', 'version'];

    protected function casts(): array
    {
        return [
            'floors' => 'integer',
            'floor_area_sqm' => 'float',
            'year_built' => 'integer',
            'footprint_area_sqm' => 'float',
            'version' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn (Building $b) => $b->version = $b->version + 1);
    }

    /** @return BelongsTo<Parcel, $this> */
    public function parcel(): BelongsTo
    {
        return $this->belongsTo(Parcel::class);
    }
}
