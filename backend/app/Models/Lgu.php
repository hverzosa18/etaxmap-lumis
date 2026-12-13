<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;
use OwenIt\Auditing\Contracts\Auditable;

/**
 * A local government unit: the tenant. Every LGU's data is isolated from every other's.
 */
class Lgu extends Model implements Auditable
{
    use Audited;

    protected $fillable = [
        'name', 'type', 'province', 'region', 'psgc_code', 'correspondence_code',
        'income_class', 'office_name', 'pin_format', 'config', 'logo_path',
    ];

    protected function casts(): array
    {
        return ['config' => 'array'];
    }

    /** Temporary link to the uploaded logo, or null when there is none. */
    public function logoUrl(): ?string
    {
        return $this->logo_path ? Storage::disk('s3')->temporaryUrl($this->logo_path, now()->addHour()) : null;
    }

    /** @return HasMany<User, $this> */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /** @return HasMany<Barangay, $this> */
    public function barangays(): HasMany
    {
        return $this->hasMany(Barangay::class);
    }
}
