<?php

namespace App\Domain\Barangays;

use RuntimeException;

/**
 * Reads barangays from a PSA PSGC publication saved as CSV. Column names vary between
 * releases, so columns are found by header text: the 10-digit code, the name, the 9-digit
 * correspondence code and the geographic level (rows other than barangays are skipped).
 */
final class PsgcBarangayFile
{
    /**
     * @return list<array{psgc_code: ?string, correspondence_code: ?string, name: string}>
     */
    public static function read(string $path): array
    {
        $handle = @fopen($path, 'r');
        if ($handle === false) {
            throw new RuntimeException("Cannot open {$path}.");
        }

        $first = (string) fgets($handle);
        $delimiter = collect([',', ';', "\t"])->sortByDesc(fn ($d) => substr_count($first, $d))->first();
        rewind($handle);

        $header = fgetcsv($handle, 0, $delimiter, '"', '');
        if (! $header) {
            throw new RuntimeException('The file is empty.');
        }
        $header = array_map(fn ($h) => strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $h) ?? '')), $header);

        $find = function (array $candidates) use ($header): ?int {
            foreach ($header as $i => $h) {
                foreach ($candidates as $c) {
                    if ($h === $c || str_contains($h, $c)) {
                        return $i;
                    }
                }
            }

            return null;
        };
        $corr = $find(['correspondence']);
        $code = $find(['10-digit', '10 digit', 'psgc']);
        if ($code === $corr) {
            $code = null;
        }
        $name = $find(['name']);
        $level = $find(['geographic level', 'geolevel', 'level']);

        if ($name === null || ($code === null && $corr === null)) {
            throw new RuntimeException('Could not find the name and PSGC code columns. Expected headers like "10-digit PSGC", "Name", "Correspondence Code", "Geographic Level".');
        }

        $rows = [];
        while (($row = fgetcsv($handle, 0, $delimiter, '"', '')) !== false) {
            if ($level !== null && ! in_array(strtolower(trim((string) ($row[$level] ?? ''))), ['bgy', 'barangay'], true)) {
                continue;
            }
            $n = trim((string) ($row[$name] ?? ''));
            if ($n === '') {
                continue;
            }
            $rows[] = [
                'psgc_code' => self::digits($code !== null ? ($row[$code] ?? null) : null, 10),
                'correspondence_code' => self::digits($corr !== null ? ($row[$corr] ?? null) : null, 9),
                'name' => $n,
            ];
        }
        fclose($handle);

        return $rows;
    }

    /** Normalizes a code: digits only, left-padded (spreadsheets drop leading zeros). */
    private static function digits(mixed $value, int $length): ?string
    {
        $d = preg_replace('/\D/', '', (string) $value) ?? '';
        if ($d === '' || strlen($d) > $length) {
            return null;
        }

        return str_pad($d, $length, '0', STR_PAD_LEFT);
    }

    /** Lower-case, no accents, no "Barangay"/"Brgy." prefix, single spaces: for matching names. */
    public static function normalizeName(string $name): string
    {
        $n = strtolower(trim((string) iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name)));
        $n = preg_replace('/^(barangay|brgy\.?|bgy\.?)\s+/', '', $n) ?? $n;
        $n = preg_replace('/\s*\(pob\.?\)|\s*\(poblacion\)/', ' poblacion', $n) ?? $n;
        $n = preg_replace('/[^a-z0-9]+/', ' ', $n) ?? $n;

        return trim($n);
    }
}
