<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use App\Models\Concerns\BelongsToLgu;
use Database\Factories\OwnerFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use OwenIt\Auditing\Contracts\Auditable;

/** A property owner in one LGU (plan Day 16). */
class Owner extends Model implements Auditable
{
    use Audited, BelongsToLgu;

    /** @use HasFactory<OwnerFactory> */
    use HasFactory;

    public const KINDS = ['individual', 'company', 'government', 'other'];

    /** Name similarity (0 to 1) from which another owner counts as a likely duplicate. */
    public const DUPLICATE_SIMILARITY = 0.6;

    protected $fillable = ['lgu_id', 'kind', 'name', 'tin', 'address', 'contact_number', 'email', 'remarks'];

    /** @return HasMany<Parcel, $this> */
    public function parcels(): HasMany
    {
        return $this->hasMany(Parcel::class);
    }

    /** TIN as printed on BIR forms: 123-456-789 or 123-456-789-000. */
    public function formattedTin(): ?string
    {
        return $this->tin ? implode('-', str_split($this->tin, 3)) : null;
    }

    /**
     * Owners whose name matches the search, best match first. Matches whole names and words
     * within names ("dela cruz" finds "Juan Dela Cruz"), and tolerates typos.
     *
     * @param  Builder<Owner>  $query
     */
    public function scopeSearch(Builder $query, string $term): void
    {
        $term = mb_strtolower(trim($term));
        $query->where(fn (Builder $q) => $q
            ->whereRaw('lower(name) % ?', [$term])
            ->orWhereRaw('lower(name) like ?', ['%'.addcslashes($term, '%_\\').'%'])
            ->orWhereRaw('? <% lower(name)', [$term]))
            ->orderByRaw('greatest(similarity(lower(name), ?), word_similarity(?, lower(name))) desc', [$term, $term])
            ->orderBy('name');
    }

    /**
     * Other owners that are probably the same person or company: same TIN, or a very
     * similar name.
     *
     * @return Collection<int, static>
     */
    public static function likelyDuplicates(string $name, ?string $tin = null, ?int $except = null)
    {
        $name = mb_strtolower(trim($name));

        return static::query()
            ->when($except, fn (Builder $q) => $q->whereKeyNot($except))
            ->where(fn (Builder $q) => $q
                ->whereRaw('similarity(lower(name), ?) >= ?', [$name, self::DUPLICATE_SIMILARITY])
                ->when($tin, fn (Builder $q) => $q->orWhere('tin', $tin)))
            ->select('*')
            ->selectRaw('similarity(lower(name), ?) as name_similarity', [$name])
            ->orderByRaw('similarity(lower(name), ?) desc', [$name])
            ->limit(5)
            ->get();
    }
}
