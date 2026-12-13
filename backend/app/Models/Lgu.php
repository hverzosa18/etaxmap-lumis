<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A local government unit: the tenant. Every LGU's data is isolated from every other's.
 */
class Lgu extends Model
{
    protected $fillable = [
        'name', 'type', 'province', 'region', 'psgc_code', 'correspondence_code',
        'income_class', 'office_name', 'pin_format', 'config', 'logo_path',
    ];

    protected function casts(): array
    {
        return ['config' => 'array'];
    }

    /** @return HasMany<Barangay, $this> */
    public function barangays(): HasMany
    {
        return $this->hasMany(Barangay::class);
    }
}
