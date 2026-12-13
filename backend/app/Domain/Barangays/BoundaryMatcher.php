<?php

namespace App\Domain\Barangays;

use App\Models\Barangay;
use Illuminate\Support\Collection;

/**
 * Suggests which barangay an uploaded polygon is: first by a property holding its 10- or
 * 9-digit PSGC code, then by a property holding its name. A barangay is suggested only once.
 */
final class BoundaryMatcher
{
    /** @var array<int, true> */
    private array $taken = [];

    /** @param Collection<int, Barangay> $barangays */
    public function __construct(private Collection $barangays) {}

    /**
     * @param  array<string, mixed>  $properties
     * @return array{0: ?int, 1: ?string} barangay id and how it was matched
     */
    public function match(array $properties): array
    {
        $values = collect($properties)->filter(fn ($v) => is_scalar($v) && $v !== '')->map(fn ($v) => trim((string) $v));

        foreach ($values as $value) {
            $digits = preg_replace('/\D/', '', $value) ?? '';
            $hit = $this->available()->first(fn (Barangay $b) => ($b->psgc_code && $digits === $b->psgc_code)
                || ($b->correspondence_code && $digits === $b->correspondence_code));
            if ($hit) {
                return $this->take($hit, 'code');
            }
        }

        foreach ($values as $value) {
            $name = PsgcBarangayFile::normalizeName($value);
            if ($name === '') {
                continue;
            }
            $hit = $this->available()->first(fn (Barangay $b) => PsgcBarangayFile::normalizeName($b->name) === $name);
            if ($hit) {
                return $this->take($hit, 'name');
            }
        }

        return [null, null];
    }

    /**
     * A readable label for the feature: its name-like property, else the first text value.
     *
     * @param  array<string, mixed>  $properties
     */
    public static function label(array $properties): ?string
    {
        foreach ($properties as $key => $value) {
            if (is_scalar($value) && preg_match('/name|brgy|barangay|bgy|^adm4_en$/i', (string) $key) && trim((string) $value) !== '') {
                return mb_substr(trim((string) $value), 0, 255);
            }
        }
        foreach ($properties as $value) {
            if (is_string($value) && trim($value) !== '' && ! is_numeric($value)) {
                return mb_substr(trim($value), 0, 255);
            }
        }

        return null;
    }

    /** @return Collection<int, Barangay> */
    private function available(): Collection
    {
        return $this->barangays->reject(fn (Barangay $b) => isset($this->taken[$b->id]));
    }

    /** @return array{0: int, 1: string} */
    private function take(Barangay $barangay, string $method): array
    {
        $this->taken[$barangay->id] = true;

        return [$barangay->id, $method];
    }
}
