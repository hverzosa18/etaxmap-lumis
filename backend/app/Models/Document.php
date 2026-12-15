<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use App\Models\Concerns\BelongsToLgu;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use OwenIt\Auditing\Contracts\Auditable;

/**
 * A document about a parcel (plan Day 71): a title, tax declaration, deed or plan, as a file.
 *
 * @property int $id
 * @property int $lgu_id
 * @property int $parcel_id
 * @property string $kind
 * @property string $title
 * @property string|null $reference_no
 * @property Carbon|null $issued_on
 * @property string|null $remarks
 * @property string $path
 * @property string $original_name
 * @property string $mime
 * @property int $size
 * @property int|null $user_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Document extends Model implements Auditable
{
    use Audited, BelongsToLgu;

    public const KINDS = [
        'title' => 'Title (OCT/TCT/CCT)',
        'tax_declaration' => 'Tax declaration',
        'deed' => 'Deed of sale, donation or partition',
        'survey_plan' => 'Survey or subdivision plan',
        'technical_description' => 'Technical description',
        'court_order' => 'Court order',
        'certification' => 'Certification',
        'other' => 'Other',
    ];

    protected $fillable = ['lgu_id', 'parcel_id', 'kind', 'title', 'reference_no', 'issued_on', 'remarks', 'path', 'original_name', 'mime', 'size', 'user_id'];

    /** The stored file's place is not part of the history people read. */
    /** @var list<string> */
    protected $auditExclude = ['path', 'mime', 'size', 'original_name'];

    protected function casts(): array
    {
        return ['issued_on' => 'date'];
    }

    /** @return BelongsTo<Parcel, $this> */
    public function parcel(): BelongsTo
    {
        return $this->belongsTo(Parcel::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
