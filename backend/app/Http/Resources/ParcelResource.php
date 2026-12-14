<?php

namespace App\Http\Resources;

use App\Domain\Lgus\LguConfig;
use App\Models\Parcel;
use App\Support\Tenancy\CurrentLgu;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Parcel */
class ParcelResource extends JsonResource
{
    /** Set by the controller to include the shape (single parcel views). */
    public bool $withGeometry = false;

    /** The signed-in LGU's area tolerance, read once per request rather than per parcel. */
    public static function tolerance(): float
    {
        return once(fn () => (float) LguConfig::resolve(app(CurrentLgu::class)->get()?->config)['mapping']['area_tolerance_percent']);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $difference = $this->areaDifferencePercent();
        $tolerance = self::tolerance();

        return [
            'id' => $this->id,
            'pin' => $this->pin,
            'barangay' => $this->whenLoaded('barangay', fn () => ['id' => $this->barangay->id, 'name' => $this->barangay->name]),
            'barangay_id' => $this->barangay_id,
            'section' => $this->section,
            'lot_no' => $this->lot_no,
            'block_no' => $this->block_no,
            'survey_no' => $this->survey_no,
            'title_no' => $this->title_no,
            'owner' => $this->whenLoaded('owner', fn () => $this->owner ? ['id' => $this->owner->id, 'name' => $this->owner->name] : null),
            'owner_id' => $this->owner_id,
            'classification' => $this->classification,
            'area_sqm' => $this->area_sqm,
            'titled_area_sqm' => $this->titled_area_sqm,
            'area_difference_percent' => $difference,
            'assessment_status' => $this->assessment_status,
            // Tax status is for assessors and the treasurer only.
            'tax_status' => $this->when($request->user()?->can('viewTaxStatus', Parcel::class) ?? false, $this->tax_status),
            'has_geometry' => $this->geom !== null,
            'geometry' => $this->when($this->withGeometry, fn () => $this->geom),
            'warnings' => $difference !== null && abs($difference) > $tolerance
                ? [['code' => 'area_mismatch', 'message' => sprintf('The mapped area (%s m²) is %s%% %s than the titled area (%s m²); the tolerance is %s%%.',
                    number_format((float) $this->area_sqm, 2), abs($difference), $difference > 0 ? 'larger' : 'smaller',
                    number_format((float) $this->titled_area_sqm, 2), $tolerance)]]
                : [],
            'remarks' => $this->remarks,
            // Where an imported parcel came from, e.g. "gis-app:san_juan_maps_09_27:1234".
            'source_ref' => $this->source_ref,
            // Replaced by a split or merge (plan Days 36-37): kept, with its PIN, but read-only.
            'retired_at' => $this->retired_at?->toIso8601String(),
            // Retired on its own (not by a split or merge): why and by whom.
            'retired_reason' => $this->retired_reason,
            'retired_by' => $this->whenLoaded('retiredBy', fn () => $this->retiredBy?->name),
            // Where it came from and what replaced it.
            'parents' => $this->whenLoaded('parents', fn () => $this->parents->map(fn (Parcel $p) => ['id' => $p->id, 'pin' => $p->pin, 'kind' => $p->getRelationValue('pivot')?->getAttribute('kind')])->values()),
            'children' => $this->whenLoaded('children', fn () => $this->children->map(fn (Parcel $p) => ['id' => $p->id, 'pin' => $p->pin, 'kind' => $p->getRelationValue('pivot')?->getAttribute('kind')])->values()),
            'version' => $this->version,
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
