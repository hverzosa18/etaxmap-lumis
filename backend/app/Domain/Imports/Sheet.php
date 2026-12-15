<?php

namespace App\Domain\Imports;

use DateTimeImmutable;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * A small spreadsheet read whole (machinery and business imports, plan Days 64 and 68): the first
 * sheet of a CSV, Excel or OpenDocument file, every cell as text, with helpers for the values.
 */
final class Sheet
{
    /**
     * The sheet's rows as column => text.
     *
     * @return list<array<string, string>>
     */
    public static function read(string $file, string $extension): array
    {
        $args = ['ogr2ogr', '-f', 'GeoJSONSeq', '/vsistdout/', $file];
        if ($extension === 'csv') {
            array_push($args, '-oo', 'AUTODETECT_TYPE=NO');
        } else {
            // The first sheet only.
            $info = Process::timeout(60)->run(['ogrinfo', '-ro', '-so', '-json', $file]);
            $layers = json_decode($info->output(), true)['layers'] ?? null;
            if (! $info->successful() || ! is_array($layers) || $layers === []) {
                throw new RuntimeException('The file could not be read: '.ImportReader::gdalError($info->errorOutput()));
            }
            array_push($args, (string) $layers[0]['name'], '-oo', 'FIELD_TYPES=STRING', '-oo', 'HEADERS=FORCE');
        }
        $result = Process::timeout(120)->run($args);
        if (! $result->successful()) {
            throw new RuntimeException('The file could not be read: '.ImportReader::gdalError($result->errorOutput()));
        }
        $rows = [];
        foreach (explode("\n", $result->output()) as $line) {
            $feature = json_decode(trim($line, "\x1e\r\n "), true);
            if (is_array($feature) && is_array($feature['properties'] ?? null)) {
                $rows[] = array_map(fn ($v) => is_scalar($v) ? trim((string) $v) : '', $feature['properties']);
            }
        }

        return $rows;
    }

    /**
     * Which column holds each field, and the columns not used. A field matches its own name or
     * any of its aliases, compared in lower case without punctuation.
     *
     * @param  list<string>  $headers
     * @param  array<string, list<string>>  $aliases
     * @return array{0: array<string, string>, 1: list<string>}
     */
    public static function columns(array $headers, array $aliases): array
    {
        $norm = fn (string $s) => trim((string) preg_replace('/[^a-z0-9]+/', ' ', strtolower($s)));
        $map = [];
        $unknown = [];
        foreach ($headers as $header) {
            $key = $norm($header);
            $field = null;
            foreach ($aliases as $f => $names) {
                if (in_array($key, $names, true) || $key === str_replace('_', ' ', $f)) {
                    $field = $f;
                    break;
                }
            }
            if ($field !== null && ! isset($map[$field])) {
                $map[$field] = $header;
            } else {
                $unknown[] = $header;
            }
        }

        return [$map, $unknown];
    }

    /** A number with commas, peso signs or spaces; null when it is not one. */
    public static function number(string $value): ?float
    {
        $clean = str_replace([',', '₱', 'PHP', 'Php', ' '], '', $value);

        return is_numeric($clean) ? (float) $clean : null;
    }

    /** A date as Y-m-d: 2019-05-31, 2019/05/31, 05/31/2019 (month first) or May 31, 2019, with or without a time. */
    public static function date(string $value): ?string
    {
        $value = trim((string) preg_replace('/[ T]\d{1,2}:\d{2}(:\d{2})?(\.\d+)?$/', '', trim($value)));
        foreach (['Y-m-d', 'Y/m/d', 'm/d/Y', 'm-d-Y', 'F j, Y', 'M j, Y', 'j F Y', 'j M Y'] as $format) {
            $d = DateTimeImmutable::createFromFormat('!'.$format, $value);
            $problems = DateTimeImmutable::getLastErrors();
            if ($d !== false && ($problems === false || $problems['warning_count'] + $problems['error_count'] === 0)) {
                return $d->format('Y-m-d');
            }
        }

        return null;
    }

    /**
     * A code or its label (or the label's first words, e.g. "Power").
     *
     * @param  array<string, string>  $options
     */
    public static function choice(string $value, array $options): ?string
    {
        $v = strtolower(trim($value));
        foreach ($options as $code => $label) {
            $l = strtolower($label);
            if ($v === $code || $v === str_replace('_', ' ', $code) || $v === $l || ($v !== '' && str_starts_with($l, $v.' '))) {
                return $code;
            }
        }

        return null;
    }
}
