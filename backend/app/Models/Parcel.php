<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use App\Models\Concerns\BelongsToLgu;
use App\Support\Auditing\GeometryRedactor;
use Clickbar\Magellan\Data\Geometries\MultiPolygon;
use Database\Factories\ParcelFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use OwenIt\Auditing\Contracts\Auditable;

/**
 * A land parcel (plan Day 17). The database repairs the shape and sets area_sqm on every
 * save; titled_area_sqm is what the title says.
 *
 * @property MultiPolygon|null $geom
 * @property float|null $area_sqm
 * @property float|null $titled_area_sqm
 * @property string|null $classification
 * @property string|null $source_ref
 * @property Carbon|null $retired_at
 * @property string|null $retired_reason why it was retired on its own (null after a split or merge)
 * @property int|null $retired_by
 */
class Parcel extends Model implements Auditable
{
    use Audited {
        transformAudit as tenantAudit;
    }
    use BelongsToLgu;

    /** @use HasFactory<ParcelFactory> */
    use HasFactory;

    /** Assessment progress, as shown in the prototype. FAAS approval sets "assessed" (Phase 4). */
    public const ASSESSMENT_STATUSES = ['draft', 'unassessed', 'for_appraisal', 'assessed'];

    /** Real property tax status, from the treasurer (null: none yet). */
    public const TAX_STATUSES = ['paid', 'unpaid', 'delinquent'];

    protected $fillable = [
        'lgu_id', 'barangay_id', 'pin', 'section', 'lot_no', 'block_no', 'survey_no', 'title_no', 'owner_id',
        'classification', 'geom', 'titled_area_sqm', 'assessment_status', 'tax_status', 'remarks',
    ];

    /**
     * The database sets these; the shape is audited through geom below.
     *
     * @var list<string>
     */
    protected array $auditExclude = ['area_sqm', 'version'];

    /**
     * The shape is audited as "changed" with its area, not as thousands of coordinates.
     *
     * @var array<string, class-string>
     */
    protected array $attributeModifiers = ['geom' => GeometryRedactor::class];

    protected function casts(): array
    {
        return [
            'geom' => MultiPolygon::class,
            'area_sqm' => 'float',
            'titled_area_sqm' => 'float',
            'section' => 'integer',
            'version' => 'integer',
            'retired_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (Parcel $parcel) {
            // Keep the shape being replaced (plan Day 32). The row still holds it at this point.
            if ($parcel->isDirty('geom')) {
                DB::insert('insert into parcel_geometry_versions (lgu_id, parcel_id, version, geom, area_sqm, replaced_by, replaced_at)
                    select lgu_id, id, version, geom, area_sqm, ?, now() from parcels where id = ? and geom is not null',
                    [auth()->id(), $parcel->id]);
            }
            $parcel->version = $parcel->version + 1;
        });
    }

    /**
     * Parcels still in use: not replaced by a split or merge (plan Days 36-37).
     *
     * @param  Builder<Parcel>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull($query->qualifyColumn('retired_at'));
    }

    /** @return BelongsTo<User, $this> */
    public function retiredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'retired_by');
    }

    /** @return HasMany<Machinery, $this> */
    public function machinery(): HasMany
    {
        return $this->hasMany(Machinery::class);
    }

    /** @return HasMany<Building, $this> */
    public function buildings(): HasMany
    {
        return $this->hasMany(Building::class);
    }

    public function isRetired(): bool
    {
        return $this->retired_at !== null;
    }

    /**
     * Parcels this one came from (split or merge).
     *
     * @return BelongsToMany<Parcel, $this>
     */
    public function parents(): BelongsToMany
    {
        return $this->belongsToMany(Parcel::class, 'parcel_lineage', 'child_id', 'parent_id')->withPivot('kind', 'created_at');
    }

    /**
     * Parcels made from this one (split or merge).
     *
     * @return BelongsToMany<Parcel, $this>
     */
    public function children(): BelongsToMany
    {
        return $this->belongsToMany(Parcel::class, 'parcel_lineage', 'parent_id', 'child_id')->withPivot('kind', 'created_at');
    }

    /** @return BelongsTo<Barangay, $this> */
    public function barangay(): BelongsTo
    {
        return $this->belongsTo(Barangay::class);
    }

    /** @return BelongsTo<Owner, $this> */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(Owner::class);
    }

    /**
     * How far the mapped area is from the titled area, in percent of the titled area
     * (positive: the map shows more land). Null when either is unknown.
     */
    public function areaDifferencePercent(): ?float
    {
        if (! $this->area_sqm || ! $this->titled_area_sqm) {
            return null;
        }

        return round(($this->area_sqm - $this->titled_area_sqm) / $this->titled_area_sqm * 100, 1);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function transformAudit(array $data): array
    {
        $data = $this->tenantAudit($data);

        // Record the shape by name, not as the redacted geom value.
        unset($data['old_values']['geom'], $data['new_values']['geom']);
        if ($data['event'] === 'created' && $this->geom !== null) {
            $data['new_values']['geometry'] = 'drawn';
        }
        if ($data['event'] === 'updated' && $this->wasChanged('geom')) {
            $data['old_values']['geometry'] = $this->getOriginal('area_sqm') !== null
                ? 'previous shape ('.number_format((float) $this->getOriginal('area_sqm'), 2).' m²)'
                : null;
            $data['new_values']['geometry'] = $this->geom ? 'changed' : 'removed';
        }

        return $data;
    }
}
