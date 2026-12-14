<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use App\Models\Concerns\BelongsToLgu;
use Illuminate\Database\Eloquent\Model;
use OwenIt\Auditing\Contracts\Auditable;

/**
 * @property array<string, string>|null $pin_codes
 * @property string|null $boundary_source uploaded (official file), traced (from parcels) or drawn (edited on the map)
 */
class Barangay extends Model implements Auditable
{
    use Audited, BelongsToLgu;

    protected $fillable = ['lgu_id', 'name', 'psgc_code', 'correspondence_code', 'pin_codes'];

    protected function casts(): array
    {
        // The barangay's own PIN segments, e.g. {"district": "01", "barangay": "003"} (plan Day 38).
        return ['pin_codes' => 'array'];
    }
}
