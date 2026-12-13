<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use OwenIt\Auditing\Contracts\Auditable;

/**
 * A local government unit: the tenant. Every LGU's data is isolated from every other's.
 *
 * @property array<string, mixed>|null $config
 */
class Lgu extends Model implements Auditable
{
    use Audited;

    protected $fillable = [
        'name', 'type', 'province', 'region', 'psgc_code', 'correspondence_code',
        'income_class', 'office_name', 'config', 'logo_path',
    ];

    protected function casts(): array
    {
        return ['config' => 'array'];
    }

    /**
     * Link to the logo through the API (signed-in users of this LGU only), or null. The file
     * name in the query string changes with each upload, so browsers never show a stale logo.
     */
    public function logoUrl(): ?string
    {
        return $this->logo_path ? '/api/lgu/logo?v='.substr(md5($this->logo_path), 0, 12) : null;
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
