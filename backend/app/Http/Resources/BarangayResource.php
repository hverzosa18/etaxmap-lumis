<?php

namespace App\Http\Resources;

use App\Models\Barangay;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Barangay */
class BarangayResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'psgc_code' => $this->psgc_code,
            'correspondence_code' => $this->correspondence_code,
            'has_boundary' => (bool) ($this->getAttribute('has_boundary') ?? false),
            // 'uploaded' (official file) or 'traced' (provisional, drawn from parcels).
            'boundary_source' => $this->getAttribute('boundary_source'),
            // Fixed PIN segments of this barangay (plan Day 38).
            'pin_codes' => (object) ($this->pin_codes ?? []),
            // Inventory counts of active parcels (plan Day 73).
            'parcels' => (int) ($this->getAttribute('parcels') ?? 0),
            'parcels_without_pin' => (int) ($this->getAttribute('parcels_without_pin') ?? 0),
            'parcels_without_geometry' => (int) ($this->getAttribute('parcels_without_geometry') ?? 0),
            'buildings' => (int) ($this->getAttribute('buildings') ?? 0),
            'businesses' => (int) ($this->getAttribute('businesses') ?? 0),
        ];
    }
}
