<?php

namespace App\Domain\Machinery;

use App\Domain\Imports\ImportReader;
use App\Domain\Lgus\LguConfig;
use App\Http\Controllers\MachineryController;
use App\Models\Building;
use App\Models\Lgu;
use App\Models\Machinery;
use App\Models\Parcel;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Machinery from a spreadsheet (plan Day 64): one machine per row, found by its parcel's PIN.
 * Every row is checked first; nothing is saved unless all rows are right.
 */
final class MachineryImport
{
    public const MAX_ROWS = 5000;

    /** Errors listed back, at most. */
    public const MAX_ERRORS = 200;

    /** Column names the sheet may use for each field (compared in lower case, without punctuation). */
    public const COLUMNS = [
        'pin' => ['pin', 'property index number', 'parcel pin'],
        'building' => ['building', 'building name'],
        'name' => ['name', 'machine', 'machinery', 'description'],
        'kind' => ['kind', 'type', 'machine type'],
        'brand' => ['brand', 'make', 'manufacturer'],
        'model' => ['model'],
        'serial_no' => ['serial no', 'serial number', 'serial'],
        'capacity' => ['capacity', 'rating'],
        'date_acquired' => ['date acquired', 'acquired', 'acquisition date'],
        'date_operated' => ['date operated', 'date first operated', 'operated', 'date installed', 'operation date'],
        'acquisition_cost' => ['acquisition cost', 'cost', 'purchase cost'],
        'freight_cost' => ['freight cost', 'freight'],
        'installation_cost' => ['installation cost', 'installation'],
        'other_cost' => ['other cost', 'other costs', 'insurance'],
        'useful_life_years' => ['useful life years', 'useful life', 'economic life'],
        'condition' => ['condition'],
        'status' => ['status'],
        'remarks' => ['remarks', 'notes'],
    ];

    /** @var array<string, mixed> */
    private array $config;

    public function __construct(private int $lguId)
    {
        $this->config = LguConfig::resolve(Lgu::find($lguId)?->config);
    }

    /**
     * Reads and checks the file; saves every row when all are right and $save is set.
     *
     * @return array{rows: int, saved: int, errors: list<array{row: int, field: string|null, message: string}>, more_errors: int, columns: list<string>, unknown_columns: list<string>, preview: list<array<string, mixed>>}
     */
    public function run(string $file, string $extension, int $userId, bool $save): array
    {
        $rows = self::read($file, $extension);
        if ($rows === []) {
            throw new RuntimeException('The file has no rows under its header row.');
        }
        if (count($rows) > self::MAX_ROWS) {
            throw new RuntimeException('The file has '.number_format(count($rows)).' rows. Import at most '.number_format(self::MAX_ROWS).' at a time.');
        }
        [$map, $unknown] = self::columns(array_keys($rows[0]));
        foreach (['pin', 'name', 'acquisition_cost'] as $needed) {
            if (! isset($map[$needed])) {
                throw new RuntimeException('The file has no '.self::COLUMNS[$needed][0].' column. Use the template, or name the columns as it does.');
            }
        }

        $errors = [];
        $ready = [];
        $parcels = $this->parcels($rows, $map['pin']);
        foreach ($rows as $i => $raw) {
            $rowNo = $i + 2; // the header is row 1
            $fields = [];
            foreach ($map as $field => $column) {
                $fields[$field] = trim((string) ($raw[$column] ?? ''));
            }
            if (implode('', $fields) === '') {
                continue; // a blank row
            }
            $rowErrors = [];
            $parcel = $parcels[$this->pin($fields['pin'] ?? '')] ?? null;
            if ($parcel === null) {
                $rowErrors[] = ['pin', ($fields['pin'] ?? '') === '' ? 'The PIN is missing.' : "No active parcel has PIN {$fields['pin']}."];
            }
            $data = $this->values($fields, $rowErrors);
            if ($parcel !== null && ($fields['building'] ?? '') !== '') {
                $data['building_id'] = $this->building($parcel, $fields['building'], $rowErrors);
            }
            if ($parcel !== null && $rowErrors === []) {
                $v = validator($data, MachineryController::rules(false), MachineryController::messages());
                $v->after(fn ($v) => MachineryController::checkTogether($v, $parcel->id));
                foreach ($v->errors()->messages() as $field => $messages) {
                    $rowErrors[] = [$field, $messages[0]];
                }
            }
            foreach ($rowErrors as [$field, $message]) {
                $errors[] = ['row' => $rowNo, 'field' => $field, 'message' => $message];
            }
            if ($rowErrors === [] && $parcel !== null) {
                $ready[] = [$parcel, $data, $rowNo];
            }
        }

        $saved = 0;
        if ($save && $errors === []) {
            DB::transaction(function () use ($ready, $userId, &$saved) {
                foreach ($ready as [$parcel, $data]) {
                    Machinery::create([...MachineryController::fields($data), 'lgu_id' => $this->lguId, 'parcel_id' => $parcel->id, 'created_by' => $userId]);
                    $saved++;
                }
            });
        }

        return [
            'rows' => count($ready) + count(array_unique(array_column($errors, 'row'))),
            'saved' => $saved,
            'errors' => array_slice($errors, 0, self::MAX_ERRORS),
            'more_errors' => max(0, count($errors) - self::MAX_ERRORS),
            'columns' => array_keys($map),
            'unknown_columns' => $unknown,
            'preview' => array_map(fn ($r) => ['row' => $r[2], 'pin' => $r[0]->pin, 'name' => $r[1]['name'], 'kind' => $r[1]['kind'], 'acquisition_cost' => $r[1]['acquisition_cost']], array_slice($ready, 0, 5)),
        ];
    }

    /**
     * The sheet's rows as column => text, every cell read as text.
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
                $rows[] = array_map(fn ($v) => is_scalar($v) ? (string) $v : '', $feature['properties']);
            }
        }

        return $rows;
    }

    /**
     * Which column holds each field, and the columns not used.
     *
     * @param  list<string>  $headers
     * @return array{0: array<string, string>, 1: list<string>}
     */
    public static function columns(array $headers): array
    {
        $norm = fn (string $s) => trim((string) preg_replace('/[^a-z0-9]+/', ' ', strtolower($s)));
        $map = [];
        $unknown = [];
        foreach ($headers as $header) {
            $key = $norm($header);
            $field = null;
            foreach (self::COLUMNS as $f => $names) {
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

    /**
     * The LGU's active parcels named in the sheet, by PIN.
     *
     * @param  list<array<string, string>>  $rows
     * @return array<string, Parcel>
     */
    private function parcels(array $rows, string $pinColumn): array
    {
        $pins = array_values(array_unique(array_filter(array_map(fn ($r) => $this->pin($r[$pinColumn] ?? ''), $rows))));
        $found = [];
        foreach (array_chunk($pins, 1000) as $chunk) {
            foreach (Parcel::whereIn('pin', $chunk)->whereNull('retired_at')->get(['id', 'pin', 'lgu_id', 'retired_at']) as $p) {
                $found[(string) $p->pin] = $p;
            }
        }

        return $found;
    }

    /** The PIN in the LGU's own format, so "116020210100" finds "116-02-021-01-00". */
    private function pin(string $value): string
    {
        $value = trim($value);

        return $value === '' ? '' : (LguConfig::formatPin($value, $this->config) ?? $value);
    }

    /**
     * @param  array<string, string>  $fields
     * @param  list<array{0: string, 1: string}>  $errors
     * @return array<string, mixed>
     */
    private function values(array $fields, array &$errors): array
    {
        $data = [];
        foreach (['name', 'brand', 'model', 'serial_no', 'capacity', 'remarks'] as $f) {
            $data[$f] = ($fields[$f] ?? '') === '' ? null : $fields[$f];
        }
        $data['kind'] = self::choice($fields['kind'] ?? '', Machinery::KINDS) ?? (($fields['kind'] ?? '') === '' ? 'other' : $fields['kind']);
        $data['condition'] = ($fields['condition'] ?? '') === '' ? null : (self::choice($fields['condition'], Machinery::CONDITIONS) ?? $fields['condition']);
        $data['status'] = ($fields['status'] ?? '') === '' ? 'in_use' : (self::choice($fields['status'], Machinery::STATUSES) ?? $fields['status']);
        foreach (['acquisition_cost', 'freight_cost', 'installation_cost', 'other_cost', 'useful_life_years'] as $f) {
            $raw = $fields[$f] ?? '';
            $clean = str_replace([',', '₱', 'PHP', 'Php', ' '], '', $raw);
            if ($raw === '') {
                $data[$f] = null;
            } elseif (is_numeric($clean)) {
                $data[$f] = $f === 'useful_life_years' ? (int) round((float) $clean) : (float) $clean;
            } else {
                $errors[] = [$f, "\"{$raw}\" is not a number."];
            }
        }
        foreach (['date_acquired', 'date_operated'] as $f) {
            $raw = $fields[$f] ?? '';
            if ($raw === '') {
                $data[$f] = null;
            } elseif (($date = self::date($raw)) !== null) {
                $data[$f] = $date;
            } else {
                $errors[] = [$f, "\"{$raw}\" is not a date. Write dates as 2019-05-31 or 05/31/2019."];
            }
        }

        return $data;
    }

    /**
     * A code or its label (or the label's first words, e.g. "Power").
     *
     * @param  array<string, string>  $options
     */
    private static function choice(string $value, array $options): ?string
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
     * The building named in the row: by its name on that parcel, or its number.
     *
     * @param  list<array{0: string, 1: string}>  $errors
     */
    private function building(Parcel $parcel, string $value, array &$errors): ?int
    {
        $q = Building::where('parcel_id', $parcel->id);
        $matches = ctype_digit($value) ? (clone $q)->whereKey((int) $value)->pluck('id') : collect();
        if ($matches->isEmpty()) {
            $matches = (clone $q)->whereRaw('lower(label) = ?', [strtolower($value)])->pluck('id');
        }
        if ($matches->count() === 1) {
            return (int) $matches->first();
        }
        $errors[] = ['building', $matches->isEmpty()
            ? "Parcel {$parcel->pin} has no building named \"{$value}\"."
            : "Parcel {$parcel->pin} has more than one building named \"{$value}\". Give them different names first."];

        return null;
    }
}
