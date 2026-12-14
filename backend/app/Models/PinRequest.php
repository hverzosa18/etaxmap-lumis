<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use App\Models\Concerns\BelongsToLgu;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use OwenIt\Auditing\Contracts\Auditable;

/**
 * A PIN typed by hand instead of the suggested one (plan Day 40). It waits for an Assessor,
 * who approves it (the parcel gets the PIN) or rejects it with a note.
 *
 * @property Carbon|null $decided_at
 */
class PinRequest extends Model implements Auditable
{
    use Audited, BelongsToLgu;

    public const STATUSES = ['pending', 'approved', 'rejected'];

    protected $fillable = ['lgu_id', 'parcel_id', 'pin', 'suggested_pin', 'reason', 'status', 'requested_by', 'decided_by', 'decided_at', 'decision_note'];

    protected function casts(): array
    {
        return ['decided_at' => 'datetime'];
    }

    /** @return BelongsTo<Parcel, $this> */
    public function parcel(): BelongsTo
    {
        return $this->belongsTo(Parcel::class);
    }

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
