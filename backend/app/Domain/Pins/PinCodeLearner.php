<?php

namespace App\Domain\Pins;

use App\Domain\Lgus\LguConfig;
use App\Models\Barangay;
use App\Models\Lgu;
use Illuminate\Support\Facades\DB;

/**
 * Reads the fixed PIN segments (e.g. city code, district, barangay code) from the PINs an LGU
 * already has, typically after importing its old records (plan Day 38): for each barangay, the
 * value most of its PINs use. A value every barangay shares becomes the LGU's code; the others
 * become the barangay's own codes.
 */
final class PinCodeLearner
{
    /**
     * @return array{lgu: array<string, string>, barangays: list<array{id: int, name: string, codes: array<string, string>, pins: int}>, keys: list<string>}
     */
    public static function learn(Lgu $lgu, bool $replace = false, bool $dryRun = false): array
    {
        $config = LguConfig::resolve($lgu->config);
        $format = $config['pin_format'];
        $separator = (string) $format['separator'];

        // Where each fixed segment sits in a formatted PIN.
        $slots = [];
        $position = 0;
        foreach ($format['segments'] as $segment) {
            if (! in_array($segment['key'], ['section', 'parcel'], true)) {
                $slots[$segment['key']] = [$position + 1, (int) $segment['length']];
            }
            $position += (int) $segment['length'] + strlen($separator);
        }

        $found = [];
        foreach ($slots as $key => [$from, $for]) {
            $rows = DB::select('select distinct on (barangay_id) barangay_id, code
                from (select barangay_id, substring(pin from ?::int for ?::int) as code from parcels where lgu_id = ? and pin ~ ?) x
                group by barangay_id, code
                order by barangay_id, count(*) desc', [$from, $for, $lgu->id, self::regex($config)]);
            foreach ($rows as $row) {
                $found[(int) $row->barangay_id][$key] = (string) $row->code;
            }
        }

        // Codes every barangay with PINs shares are the LGU's.
        $lguCodes = [];
        foreach (array_keys($slots) as $key) {
            $values = array_unique(array_column($found, $key));
            if (count($values) === 1 && count($found) > 1) {
                $lguCodes[$key] = (string) reset($values);
            }
        }

        $pins = collect(DB::select('select barangay_id, count(*) as n from parcels where lgu_id = ? and pin is not null group by barangay_id', [$lgu->id]))
            ->pluck('n', 'barangay_id');
        $barangays = [];
        foreach (Barangay::withoutGlobalScopes()->where('lgu_id', $lgu->id)->orderBy('name')->get() as $barangay) {
            $own = array_diff_key($found[$barangay->id] ?? [], $lguCodes);
            if ($own === []) {
                continue;
            }
            $codes = $replace ? $own : array_merge($own, array_filter((array) $barangay->pin_codes));
            $barangays[] = ['id' => $barangay->id, 'name' => $barangay->name, 'codes' => $codes, 'pins' => (int) ($pins[$barangay->id] ?? 0)];
            if (! $dryRun) {
                $barangay->pin_codes = $codes;
                $barangay->save();
            }
        }

        if (! $dryRun && $lguCodes !== []) {
            $stored = $lgu->config ?? [];
            $stored['pin_format'] = $format;
            $stored['pin_format']['codes'] = $replace ? $lguCodes : array_merge($lguCodes, (array) ($format['codes'] ?? []));
            $lgu->config = $stored;
            $lgu->save();
        }

        return ['lgu' => $lguCodes, 'barangays' => $barangays, 'keys' => array_keys($slots)];
    }

    /**
     * A PostgreSQL regular expression for PINs in the LGU's format.
     *
     * @param  array<string, mixed>  $config  resolved config
     */
    private static function regex(array $config): string
    {
        $parts = array_map(fn (array $s) => '[0-9]{'.(int) $s['length'].'}', $config['pin_format']['segments']);

        return '^'.implode(preg_quote((string) $config['pin_format']['separator']), $parts).'$';
    }
}
