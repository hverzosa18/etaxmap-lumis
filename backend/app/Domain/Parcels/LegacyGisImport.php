<?php

namespace App\Domain\Parcels;

use App\Domain\Gis\ParcelTiles;
use App\Domain\Lgus\LguConfig;
use App\Models\Barangay;
use App\Models\Lgu;
use Generator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Imports parcels from the LGU's earlier GIS app (a PostgreSQL dump with tables such as
 * san_juan_maps_09_27: fid, geom in EPSG:3857, brgy_name, pin_code, section_code, ...).
 *
 * Reads the table's rows straight from the .sql dump file, so no second database is needed.
 * In one transaction it:
 * - pads PINs to the LGU's format (116-02-018-01-09 → 116-02-018-01-009);
 * - matches barangays by name, ignoring accents, case, punctuation and "Sta"/"St" spellings;
 * - turns shapes into WGS 84; the parcels trigger repairs invalid ones and computes areas;
 * - keeps one parcel per PIN: exact copies are skipped, and other parcels sharing a PIN are
 *   imported without one, with a remark, for a person to resolve;
 * - leaves the class empty ("not classified"): the old system had none;
 * - records each parcel's origin in source_ref, so a second run can replace the first.
 * A dry run does all of this and rolls it back, so its report is exactly what would happen.
 */
class LegacyGisImport
{
    /** Philippines, with a margin (same bounds as SaveParcelRequest). */
    private const PH = [114.0, 4.0, 127.5, 22.0];

    /** @var array<string, int> */
    private array $counts = [
        'rows' => 0, 'imported' => 0, 'with_pin' => 0, 'pin_padded' => 0, 'pin_unusable' => 0,
        'pin_shared' => 0, 'exact_copies_skipped' => 0, 'pin_taken' => 0, 'shape_repaired' => 0,
        'no_shape' => 0, 'outside_philippines' => 0, 'overlapping_pairs' => 0, 'replaced' => 0,
    ];

    /** @var array<string, int> barangay name => parcels */
    private array $byBarangay = [];

    /** @var list<string> */
    private array $problems = [];

    public function __construct(
        private readonly Lgu $lgu,
        private readonly string $table,
        private readonly int $sourceSrid = 3857,
        private readonly string $sourceName = 'gis-app',
    ) {}

    /**
     * @return array{counts: array<string, int>, by_barangay: array<string, int>, problems: list<string>}
     */
    public function run(string $dumpPath, bool $dryRun = false, bool $replace = false, bool $force = false): array
    {
        $rows = iterator_to_array(self::readCopyTable($dumpPath, $this->table), false);
        if ($rows === []) {
            throw new RuntimeException("No rows for table \"{$this->table}\" in {$dumpPath}.");
        }
        $this->counts['rows'] = count($rows);
        $barangays = $this->matchBarangays($rows);
        $config = LguConfig::resolve($this->lgu->config);

        DB::beginTransaction();
        try {
            $this->clearEarlierImport($replace, $force);
            $rows = $this->assignPins($rows, $config);
            $this->insert($rows, $barangays, $config);
            $this->countOverlaps();
            $dryRun ? DB::rollBack() : DB::commit();
            if (! $dryRun) {
                ParcelTiles::bump($this->lgu->id); // inserted with SQL, past the model's events
            }
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }
        ksort($this->byBarangay);

        return ['counts' => $this->counts, 'by_barangay' => $this->byBarangay, 'problems' => $this->problems];
    }

    /**
     * Rows of one table's COPY block in a pg_dump text file, as column => value (null for \N).
     *
     * @return Generator<int, array<string, string|null>>
     */
    public static function readCopyTable(string $path, string $table): Generator
    {
        $file = @fopen($path, 'r');
        if ($file === false) {
            throw new RuntimeException("Cannot read {$path}.");
        }
        $columns = null;
        try {
            while (($line = fgets($file)) !== false) {
                $line = rtrim($line, "\r\n");
                if ($columns === null) {
                    if (preg_match('/^COPY (?:public\.)?"?'.preg_quote($table, '/').'"? \((.+)\) FROM stdin;$/', $line, $m)) {
                        $columns = array_map(fn ($c) => trim($c, ' "'), explode(',', $m[1]));
                    }

                    continue;
                }
                if ($line === '\\.') {
                    return;
                }
                $values = array_map(
                    fn (string $v) => $v === '\\N' ? null : strtr($v, ['\\\\' => '\\', '\\t' => "\t", '\\n' => "\n", '\\r' => "\r"]),
                    explode("\t", $line),
                );
                yield array_combine($columns, array_pad($values, count($columns), null));
            }
        } finally {
            fclose($file);
        }
    }

    /** "Sta. Lucia", "Santa Lucia" and "STA LUCIA" are one barangay; so are "Pasadena" and "Pasadeña". */
    public static function barangayKey(string $name): string
    {
        $s = Str::lower(Str::ascii($name));
        $s = preg_replace(['/\bsta\b\.?/', '/\bsto\b\.?/', '/\bst\b\.?/'], ['santa', 'santo', 'saint'], $s) ?? $s;

        return preg_replace('/[^a-z0-9]/', '', $s) ?? $s;
    }

    /**
     * @param  list<array<string, string|null>>  $rows
     * @return array<string, Barangay> source barangay name => barangay
     */
    private function matchBarangays(array $rows): array
    {
        $ours = Barangay::withoutGlobalScopes()->where('lgu_id', $this->lgu->id)->get()
            ->keyBy(fn (Barangay $b) => self::barangayKey($b->name));
        $matched = [];
        $missing = [];
        foreach (array_unique(array_map(fn ($r) => (string) ($r['brgy_name'] ?? ''), $rows)) as $name) {
            $barangay = $ours->get(self::barangayKey($name));
            $barangay ? $matched[$name] = $barangay : $missing[] = $name === '' ? '(blank)' : $name;
        }
        if ($missing !== []) {
            throw new RuntimeException('These barangays are not in '.$this->lgu->name.': '.implode(', ', $missing)
                .'. Add or rename them under LGU Settings → Barangays, then run the import again.');
        }

        return $matched;
    }

    private function sourcePrefix(): string
    {
        return "{$this->sourceName}:{$this->table}:";
    }

    private function clearEarlierImport(bool $replace, bool $force): void
    {
        $earlier = DB::table('parcels')->where('lgu_id', $this->lgu->id)->where('source_ref', 'like', $this->sourcePrefix().'%');
        $count = (clone $earlier)->count();
        if ($count === 0) {
            return;
        }
        if (! $replace) {
            throw new RuntimeException("{$count} parcels were already imported from {$this->table}. Use --replace to import them again.");
        }
        $edited = (clone $earlier)->where('version', '>', 1)->count();
        if ($edited > 0 && ! $force) {
            throw new RuntimeException("{$edited} of the imported parcels have been edited since. --replace would lose those edits; add --force if that is intended.");
        }
        $this->counts['replaced'] = $earlier->delete();
    }

    /**
     * Pads PINs, keeps one parcel per PIN, and sets aside PINs already used by other parcels.
     *
     * @param  list<array<string, string|null>>  $rows
     * @param  array<string, mixed>  $config
     * @return list<array<string, string|null>>
     */
    private function assignPins(array $rows, array $config): array
    {
        $lengths = array_map(fn (array $s) => (int) $s['length'], $config['pin_format']['segments']);
        $separator = (string) $config['pin_format']['separator'];

        foreach ($rows as &$row) {
            $row['_remark'] = null;
            $old = trim((string) $row['pin_code']);
            $row['_pin'] = $old === '' ? null : self::padPin($old, $lengths, $separator);
            if ($old !== '' && $row['_pin'] === null) {
                $this->counts['pin_unusable']++;
                $row['_remark'] = "The old PIN \"{$old}\" does not fit the PIN format, so it was not kept.";
            } elseif ($row['_pin'] !== null && $row['_pin'] !== $old) {
                $this->counts['pin_padded']++;
            }
        }
        unset($row);

        // One parcel per PIN: drop exact copies; of different shapes, the most recently edited keeps it.
        $groups = [];
        foreach ($rows as $i => $row) {
            if ($row['_pin'] !== null) {
                $groups[$row['_pin']][] = $i;
            }
        }
        $skip = [];
        foreach ($groups as $pin => $members) {
            if (count($members) < 2) {
                continue;
            }
            usort($members, fn ($a, $b) => strcmp((string) $rows[$b]['updated_at'], (string) $rows[$a]['updated_at']));
            $seen = [];
            foreach ($members as $n => $i) {
                $shape = (string) $rows[$i]['geom'];
                if (isset($seen[$shape])) {
                    $skip[$i] = true;
                    $this->counts['exact_copies_skipped']++;
                } elseif ($n > 0) {
                    $keeper = $rows[$members[0]]['fid'];
                    $rows[$i]['_pin'] = null;
                    $rows[$i]['_remark'] = "In the old system this parcel had the same PIN ({$pin}) as another (old row {$keeper}), which kept it. Give this one its own PIN.";
                    $this->counts['pin_shared']++;
                }
                $seen[$shape] = true;
            }
        }
        $rows = array_values(array_diff_key($rows, $skip));

        // PINs already used by parcels that did not come from this import.
        $wanted = array_values(array_filter(array_column($rows, '_pin')));
        $taken = [];
        foreach (array_chunk($wanted, 1000) as $chunk) {
            $taken += array_flip(DB::table('parcels')->where('lgu_id', $this->lgu->id)->whereIn('pin', $chunk)->pluck('pin')->all());
        }
        foreach ($rows as &$row) {
            if ($row['_pin'] !== null && isset($taken[$row['_pin']])) {
                $row['_remark'] = "The PIN {$row['_pin']} already belongs to another parcel in this system, so it was not kept.";
                $row['_pin'] = null;
                $this->counts['pin_taken']++;
            }
        }
        unset($row);

        return $rows;
    }

    /**
     * "116-2-18-1-9" → "116-02-018-01-009" for lengths 3-2-3-2-3; null if it cannot fit.
     *
     * @param  list<int>  $lengths
     */
    public static function padPin(string $pin, array $lengths, string $separator): ?string
    {
        $parts = preg_split('/[^0-9]+/', trim($pin), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (count($parts) !== count($lengths)) {
            return null;
        }
        foreach ($parts as $i => $part) {
            if (strlen($part) > $lengths[$i]) {
                return null;
            }
            $parts[$i] = str_pad($part, $lengths[$i], '0', STR_PAD_LEFT);
        }

        return implode($separator, $parts);
    }

    /**
     * @param  list<array<string, string|null>>  $rows
     * @param  array<string, Barangay>  $barangays
     * @param  array<string, mixed>  $config
     */
    private function insert(array $rows, array $barangays, array $config): void
    {
        // Every shape is read as the source coordinate system (EPSG:3857 for the old GIS app)
        // and turned into WGS 84. The parcels trigger then repairs it and computes its area.
        $shape = "ST_Transform(ST_SetSRID(ST_GeomFromEWKB(decode(nullif(?, ''), 'hex')), {$this->sourceSrid}), 4326)";
        [$w, $s, $e, $n] = self::PH;

        foreach (array_chunk($rows, 500) as $chunk) {
            // Check the shapes first: missing, outside the Philippines, or invalid (repaired).
            $checks = DB::select(
                'select g is null or ST_IsEmpty(g) as missing, coalesce(not ST_IsValid(g), false) as invalid,
                        coalesce(ST_XMin(g) < ? or ST_YMin(g) < ? or ST_XMax(g) > ? or ST_YMax(g) > ?, false) as outside
                 from (values '.implode(',', array_fill(0, count($chunk), "({$shape})")).') as t(g)',
                [$w, $s, $e, $n, ...array_map(fn ($r) => (string) $r['geom'], $chunk)],
            );

            $tuples = [];
            $bindings = [];
            foreach ($chunk as $k => $row) {
                $check = $checks[$k];
                if ($check->missing) {
                    $this->counts['no_shape']++;
                    $this->problems[] = "Old row {$row['fid']} has no shape; not imported.";

                    continue;
                }
                if ($check->outside) {
                    $this->counts['outside_philippines']++;
                    $this->problems[] = "Old row {$row['fid']} lies outside the Philippines (wrong coordinate system?); not imported.";

                    continue;
                }
                $this->counts['shape_repaired'] += $check->invalid ? 1 : 0;

                $barangay = $barangays[(string) $row['brgy_name']];
                $pin = $row['_pin'];
                $section = $pin !== null
                    ? LguConfig::sectionFromPin($pin, $config)
                    : (is_numeric($row['section_code']) ? (int) $row['section_code'] : null);

                $tuples[] = "(?, ?, ?, ?, null, {$shape}, ?, ?, ?, now(), now())";
                array_push($bindings, $this->lgu->id, $barangay->id, $pin, $section, (string) $row['geom'],
                    $pin !== null ? 'unassessed' : 'draft', $row['_remark'], $this->sourcePrefix().$row['fid']);

                $this->counts['imported']++;
                $this->counts['with_pin'] += $pin !== null ? 1 : 0;
                $this->byBarangay[$barangay->name] = ($this->byBarangay[$barangay->name] ?? 0) + 1;
            }
            if ($tuples !== []) {
                DB::insert('insert into parcels (lgu_id, barangay_id, pin, section, classification, geom,
                    assessment_status, remarks, source_ref, created_at, updated_at) values '.implode(',', $tuples), $bindings);
            }
        }
    }

    /** Imported parcels that overlap each other by more than 1 m², for a person to check later. */
    private function countOverlaps(): void
    {
        $this->counts['overlapping_pairs'] = (int) DB::scalar(
            'select count(*) from parcels a join parcels b
               on a.lgu_id = b.lgu_id and a.id < b.id and a.geom && b.geom
             where a.lgu_id = ? and a.source_ref like ? and b.source_ref like ?
               and ST_Area(ST_Intersection(a.geom, b.geom)::geography) > 1',
            [$this->lgu->id, $this->sourcePrefix().'%', $this->sourcePrefix().'%'],
        );
    }
}
