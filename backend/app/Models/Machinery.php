<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use App\Models\Concerns\BelongsToLgu;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use OwenIt\Auditing\Contracts\Auditable;

/**
 * A machine on a parcel (plan Day 61), valued at its original cost less depreciation (Day 62).
 *
 * @property int $id
 * @property int $lgu_id
 * @property int $parcel_id
 * @property int|null $building_id
 * @property string $name
 * @property string $kind
 * @property string|null $brand
 * @property string|null $model
 * @property string|null $serial_no
 * @property string|null $capacity
 * @property Carbon|null $date_acquired
 * @property Carbon|null $date_operated
 * @property float $acquisition_cost
 * @property float $freight_cost
 * @property float $installation_cost
 * @property float $other_cost
 * @property int|null $useful_life_years
 * @property string|null $condition
 * @property string $status
 * @property string|null $remarks
 * @property int $version
 * @property int|null $created_by
 */
class Machinery extends Model implements Auditable
{
    use Audited, BelongsToLgu;

    protected $table = 'machinery';

    public const KINDS = [
        'production' => 'Production and processing',
        'power' => 'Power (generators, transformers)',
        'heating_cooling' => 'Heating and cooling (boilers, chillers, aircon)',
        'lifting' => 'Lifting (elevators, escalators, cranes)',
        'pumping' => 'Pumps and compressors',
        'agricultural' => 'Agricultural (rice mills, dryers)',
        'telecom' => 'Telecommunications',
        'other' => 'Other',
    ];

    public const STATUSES = ['in_use' => 'In use', 'idle' => 'Idle', 'dismantled' => 'Dismantled'];

    public const CONDITIONS = Building::CONDITIONS;

    protected $fillable = [
        'lgu_id', 'parcel_id', 'building_id', 'name', 'kind', 'brand', 'model', 'serial_no', 'capacity', 'date_acquired', 'date_operated',
        'acquisition_cost', 'freight_cost', 'installation_cost', 'other_cost', 'useful_life_years', 'condition', 'status', 'remarks', 'created_by',
    ];

    /** @var list<string> */
    protected array $auditExclude = ['version'];

    protected function casts(): array
    {
        return [
            'date_acquired' => 'date',
            'date_operated' => 'date',
            'acquisition_cost' => 'float',
            'freight_cost' => 'float',
            'installation_cost' => 'float',
            'other_cost' => 'float',
            'useful_life_years' => 'integer',
            'version' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn (Machinery $m) => $m->version = $m->version + 1);
    }

    /** Acquisition cost with freight, installation and other costs: what depreciation starts from. */
    public function originalCost(): float
    {
        return round($this->acquisition_cost + $this->freight_cost + $this->installation_cost + $this->other_cost, 2);
    }

    /** @return BelongsTo<Parcel, $this> */
    public function parcel(): BelongsTo
    {
        return $this->belongsTo(Parcel::class);
    }

    /** @return BelongsTo<Building, $this> */
    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }
}
