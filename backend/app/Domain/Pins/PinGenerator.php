<?php

namespace App\Domain\Pins;

use App\Domain\Lgus\LguConfig;
use App\Models\Barangay;
use App\Models\Lgu;
use App\Models\Parcel;
use Illuminate\Support\Facades\DB;

/**
 * Makes PINs from the LGU's PIN format (plan Day 38). Every segment but the parcel number is
 * fixed for a barangay and section:
 *
 * - section: the parcel's section number;
 * - any other segment (province, municipality, district, barangay): the barangay's own code
 *   (barangays.pin_codes) or, failing that, the LGU's (config pin_format.codes).
 *
 * The parcel number is the next one in that barangay and section: one more than the highest
 * given out so far, by the counter (pin_counters) or by any PIN already in use, retired ones
 * included, so a PIN is never given out twice. The counter row is locked while a PIN is
 * assigned, so two people assigning at once never get the same number.
 */
final class PinGenerator
{
    /** @param  array<string, mixed>  $config  resolved LGU config */
    public function __construct(private readonly array $config) {}

    public static function forLgu(?Lgu $lgu): self
    {
        return new self(LguConfig::resolve($lgu?->config));
    }

    /**
     * The PIN with the parcel number left as underscores (a LIKE pattern), the position and
     * length of the number, or why there is none.
     *
     * @return array{pattern: string|null, offset: int, length: int, missing: list<string>}
     */
    public function template(Barangay $barangay, ?int $section): array
    {
        $format = $this->config['pin_format'];
        $codes = (array) ($format['codes'] ?? []);
        $own = (array) ($barangay->pin_codes ?? []);
        $separator = (string) $format['separator'];

        $parts = [];
        $missing = [];
        $offset = 0;
        $length = 0;
        $position = 0;
        foreach ($format['segments'] as $segment) {
            $key = (string) $segment['key'];
            $size = (int) $segment['length'];
            $label = self::label($key);
            if ($key === 'parcel') {
                $offset = $position;
                $length = $size;
                $parts[] = str_repeat('_', $size);
            } elseif ($key === 'section') {
                if ($section === null) {
                    $missing[] = 'the parcel has no section';
                } elseif (strlen((string) $section) > $size) {
                    $missing[] = "section {$section} does not fit the PIN's {$size}-digit section";
                }
                $parts[] = str_pad((string) $section, $size, '0', STR_PAD_LEFT);
            } else {
                $value = (string) ($own[$key] ?? $codes[$key] ?? '');
                if ($value === '' || ! ctype_digit($value)) {
                    $missing[] = "{$barangay->name} has no {$label} code for PINs";
                } elseif (strlen($value) > $size) {
                    $missing[] = "the {$label} code {$value} is longer than {$size} digits";
                }
                $parts[] = str_pad($value, $size, '0', STR_PAD_LEFT);
            }
            $position += $size + strlen($separator);
        }
        if ($length === 0) {
            $missing[] = 'the PIN format has no parcel number segment';
        }

        return [
            'pattern' => $missing === [] ? implode($separator, $parts) : null,
            'offset' => $offset,
            'length' => $length,
            'missing' => $missing,
        ];
    }

    /**
     * The PIN the parcel would get now, without giving it out.
     *
     * @return array{pin: string|null, missing: list<string>}
     */
    public function suggest(Parcel $parcel): array
    {
        return $this->suggestMany([$parcel])[$parcel->id];
    }

    /**
     * Suggestions for several parcels, numbered one after another within each section in the
     * order given, as they would be if assigned in that order.
     *
     * @param  iterable<Parcel>  $parcels  (with barangay loaded)
     * @return array<int, array{pin: string|null, missing: list<string>}>
     */
    public function suggestMany(iterable $parcels): array
    {
        $next = [];
        $out = [];
        foreach ($parcels as $parcel) {
            if ($parcel->pin !== null) {
                $out[$parcel->id] = ['pin' => $parcel->pin, 'missing' => []];

                continue;
            }
            $template = $this->template($parcel->barangay, $parcel->section);
            if ($template['pattern'] === null) {
                $out[$parcel->id] = ['pin' => null, 'missing' => $template['missing']];

                continue;
            }
            $key = $template['pattern'];
            $next[$key] ??= $this->highest($parcel->lgu_id, $parcel->barangay_id, (int) $parcel->section, $template, false) + 1;
            $number = $next[$key]++;
            $out[$parcel->id] = $number < 10 ** $template['length']
                ? ['pin' => self::fill($template, $number), 'missing' => []]
                : ['pin' => null, 'missing' => ['the section has used every parcel number']];
        }

        return $out;
    }

    /**
     * Gives the parcel the next PIN in its barangay and section, and saves it.
     *
     * @throws PinUnavailable
     */
    public function assign(Parcel $parcel): string
    {
        return DB::transaction(function () use ($parcel) {
            $locked = Parcel::whereKey($parcel->id)->lockForUpdate()->with('barangay')->firstOrFail();
            if ($locked->isRetired()) {
                throw new PinUnavailable('This parcel was replaced by a split or merge and cannot get a new PIN.');
            }
            if ($locked->pin !== null) {
                throw new PinUnavailable("This parcel already has PIN {$locked->pin}.");
            }
            $template = $this->template($locked->barangay, $locked->section);
            if ($template['pattern'] === null) {
                throw new PinUnavailable(ucfirst(implode('; ', $template['missing'])).'.');
            }

            DB::insert('insert into pin_counters (lgu_id, barangay_id, section, last_number, created_at, updated_at)
                values (?, ?, ?, 0, now(), now()) on conflict (barangay_id, section) do nothing',
                [$locked->lgu_id, $locked->barangay_id, $locked->section]);
            $number = $this->highest($locked->lgu_id, $locked->barangay_id, (int) $locked->section, $template, true) + 1;
            // A PIN typed by hand may sit above the counter: skip any number in use.
            while ($number < 10 ** $template['length'] && $this->inUse($locked->lgu_id, self::fill($template, $number))) {
                $number++;
            }
            if ($number >= 10 ** $template['length']) {
                throw new PinUnavailable('Every parcel number in this section has been used. Start a new section.');
            }

            DB::update('update pin_counters set last_number = ?, updated_at = now() where barangay_id = ? and section = ?',
                [$number, $locked->barangay_id, $locked->section]);
            $pin = self::fill($template, $number);
            $locked->pin = $pin;
            $locked->save();

            return $pin;
        });
    }

    /**
     * The highest parcel number given out in a barangay and section: by the counter, or by
     * PINs in use (retired ones too). Locks the counter row when asked.
     *
     * @param  array{pattern: string|null, offset: int, length: int, missing: list<string>}  $template
     */
    private function highest(int $lguId, int $barangayId, int $section, array $template, bool $lock): int
    {
        $counter = (int) DB::scalar('select last_number from pin_counters where barangay_id = ? and section = ?'.($lock ? ' for update' : ''),
            [$barangayId, $section]);
        $used = (int) DB::scalar("select coalesce(max(substring(pin from ?::int for ?::int)::int), 0) from parcels
            where lgu_id = ? and pin like ? and substring(pin from ?::int for ?::int) ~ '^[0-9]+$'",
            [$template['offset'] + 1, $template['length'], $lguId, $template['pattern'], $template['offset'] + 1, $template['length']]);

        return max($counter, $used);
    }

    private function inUse(int $lguId, string $pin): bool
    {
        return DB::table('parcels')->where('lgu_id', $lguId)->where('pin', $pin)->exists();
    }

    /** @param  array{pattern: string|null, offset: int, length: int, missing: list<string>}  $template */
    private static function fill(array $template, int $number): string
    {
        return substr_replace((string) $template['pattern'], str_pad((string) $number, $template['length'], '0', STR_PAD_LEFT), $template['offset'], $template['length']);
    }

    /**
     * Why a PIN typed by hand does not fit the parcel's barangay, or null when it fits: every
     * fixed segment with a known code must match it (section and parcel number are free).
     */
    public function mismatch(Barangay $barangay, string $pin): ?string
    {
        $format = $this->config['pin_format'];
        $codes = (array) ($format['codes'] ?? []);
        $own = (array) ($barangay->pin_codes ?? []);
        $digits = preg_replace('/\D/', '', $pin) ?? '';
        $offset = 0;
        foreach ($format['segments'] as $segment) {
            $key = (string) $segment['key'];
            $size = (int) $segment['length'];
            $value = substr($digits, $offset, $size);
            $offset += $size;
            if (in_array($key, ['section', 'parcel'], true)) {
                continue;
            }
            $expected = $own[$key] ?? $codes[$key] ?? null;
            if ($expected !== null && $expected !== '' && str_pad((string) $expected, $size, '0', STR_PAD_LEFT) !== $value) {
                return sprintf('The %s code in this PIN is %s, but %s uses %s.', self::label($key), $value, $barangay->name, str_pad((string) $expected, $size, '0', STR_PAD_LEFT));
            }
        }

        return null;
    }

    public static function label(string $key): string
    {
        return match ($key) {
            'municipality' => 'city/municipality',
            default => $key,
        };
    }
}
