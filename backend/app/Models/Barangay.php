<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use App\Models\Concerns\BelongsToLgu;
use Illuminate\Database\Eloquent\Model;
use OwenIt\Auditing\Contracts\Auditable;

class Barangay extends Model implements Auditable
{
    use Audited, BelongsToLgu;

    protected $fillable = ['lgu_id', 'name', 'psgc_code', 'correspondence_code'];
}
