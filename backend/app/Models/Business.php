<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use App\Models\Concerns\BelongsToLgu;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use OwenIt\Auditing\Contracts\Auditable;

/**
 * A business (plan Day 66), from the business permit office (BPLS) or recorded by hand, and the
 * parcel and building it operates on. Its positions are read and written in SQL
 * (App\Domain\Businesses\BusinessRecords).
 *
 * @property int $id
 * @property int $lgu_id
 * @property int|null $parcel_id
 * @property int|null $building_id
 * @property string|null $bpls_id
 * @property string $name
 * @property string|null $owner_name
 * @property string|null $tin
 * @property string|null $line_of_business
 * @property string $kind
 * @property string|null $address
 * @property string|null $permit_no
 * @property int|null $permit_year
 * @property string $permit_status
 * @property int|null $employees
 * @property float|null $capital
 * @property float|null $gross_sales
 * @property Carbon|null $registered_on
 * @property string|null $remarks
 * @property string|null $parcel_link
 * @property string $source
 * @property Carbon|null $synced_at
 * @property int $version
 * @property int|null $created_by
 */
class Business extends Model implements Auditable
{
    use Audited, BelongsToLgu;

    public const KINDS = [
        'retail' => 'Retail',
        'wholesale' => 'Wholesale and distribution',
        'food' => 'Food and drink',
        'services' => 'Services',
        'manufacturing' => 'Manufacturing',
        'financial' => 'Banks and financial',
        'real_estate' => 'Real estate and leasing',
        'other' => 'Other',
    ];

    public const STATUSES = ['active' => 'Active', 'expired' => 'Permit expired', 'closed' => 'Closed'];

    /** What business records may say, also through the BPLS import and sync. */
    public const FIELDS = [
        'bpls_id', 'name', 'owner_name', 'tin', 'line_of_business', 'kind', 'address', 'permit_no', 'permit_year', 'permit_status',
        'employees', 'capital', 'gross_sales', 'registered_on', 'remarks',
    ];

    protected $fillable = [...self::FIELDS, 'lgu_id', 'parcel_id', 'building_id', 'parcel_link', 'source', 'synced_at', 'created_by'];

    protected $hidden = ['location', 'map_point'];

    /** @var list<string> */
    protected array $auditExclude = ['location', 'map_point', 'version', 'synced_at'];

    protected function casts(): array
    {
        return [
            'permit_year' => 'integer',
            'employees' => 'integer',
            'capital' => 'float',
            'gross_sales' => 'float',
            'registered_on' => 'date',
            'synced_at' => 'datetime',
            'version' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn (Business $b) => $b->version = $b->version + 1);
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
