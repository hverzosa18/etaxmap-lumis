<?php

namespace App\Http\Resources;

use App\Models\Owner;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Owner */
class OwnerResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'kind' => $this->kind,
            'name' => $this->name,
            'tin' => $this->formattedTin(),
            'address' => $this->address,
            'contact_number' => $this->contact_number,
            'email' => $this->email,
            'remarks' => $this->remarks,
            'parcels_count' => $this->whenCounted('parcels'),
            'similarity' => $this->when($this->resource->getAttribute('name_similarity') !== null, fn () => round((float) $this->resource->getAttribute('name_similarity'), 2)),
        ];
    }
}
