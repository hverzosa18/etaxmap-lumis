<?php

namespace App\Domain\Imports;

use App\Models\ParcelImport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use RuntimeException;
use ZipArchive;

/**
 * Reads an uploaded file into the staging table with GDAL (plan Days 41-44), whatever its format:
 * zipped Shapefile, GeoJSON, KML, GeoPackage, DXF/DWG (CAD), CSV, Excel or OpenDocument.
 *
 * Shapes are turned into WGS 84 with ogr2ogr, from the file's own coordinate system or the one
 * chosen on upload (PRS92 and Luzon 1911 zones are offered). A file without one whose
 * coordinates already look like longitude/latitude in the Philippines is read as WGS 84.
 * Errors are worded for the person who uploaded the file.
 */
final class ImportReader
{
    /** File extension => format. */
    public const FORMATS = [
        'zip' => 'shapefile', 'geojson' => 'geojson', 'json' => 'geojson', 'kml' => 'kml', 'kmz' => 'kml', 'gpkg' => 'gpkg',
        'dxf' => 'dxf', 'dwg' => 'dwg', 'csv' => 'csv', 'xlsx' => 'xlsx', 'ods' => 'ods',
    ];

    /** Formats that carry attributes only, joined to parcels already on the map. */
    public const TABLES = ['csv', 'xlsx', 'ods'];

    /** Coordinate systems offered when a file has none. */
    public const SOURCE_SRS = [
        'EPSG:4326' => 'WGS 84 (longitude/latitude)',
        'EPSG:3121' => 'PRS92 / Philippines zone 1', 'EPSG:3122' => 'PRS92 / Philippines zone 2', 'EPSG:3123' => 'PRS92 / Philippines zone 3',
        'EPSG:3124' => 'PRS92 / Philippines zone 4', 'EPSG:3125' => 'PRS92 / Philippines zone 5',
        'EPSG:25391' => 'Luzon 1911 / Philippines zone I', 'EPSG:25392' => 'Luzon 1911 / Philippines zone II', 'EPSG:25393' => 'Luzon 1911 / Philippines zone III',
        'EPSG:25394' => 'Luzon 1911 / Philippines zone IV', 'EPSG:25395' => 'Luzon 1911 / Philippines zone V',
        'EPSG:32651' => 'WGS 84 / UTM zone 51N', 'EPSG:32650' => 'WGS 84 / UTM zone 50N', 'EPSG:3857' => 'Web Mercator',
    ];

    /** CAD fields that mean nothing to a tax mapper. */
    private const CAD_NOISE = ['PaperSpace', 'SubClasses', 'Linetype', 'EntityHandle', 'RawCodeValues'];

    private const CHUNK = 500;

    /** Philippines in longitude/latitude, with a margin. */
    private const PH = [114.0, 4.0, 127.5, 22.0];

    public static function format(string $originalName): ?string
    {
        return self::FORMATS[strtolower(pathinfo($originalName, PATHINFO_EXTENSION))] ?? null;
    }

    /** Reads $file (a local copy of the upload) into parcel_import_rows and fills in layers and columns. */
    public static function read(ParcelImport $import, string $file): void
    {
        $input = self::input($file, $import->original_name, $import->format);
        $info = self::info($input);
        $tables = in_array($import->format, self::TABLES, true);
        $layers = array_values(array_filter($info['layers'] ?? [], fn ($l) => ($l['featureCount'] ?? 0) !== 0));
        if ($layers === []) {
            throw new RuntimeException($tables ? 'The file has no rows.' : 'The file contains no map features.');
        }

        $srs = null;
        if (! $tables) {
            $srs = self::sourceSrs($import, $layers);
        }

        DB::table('parcel_import_rows')->where('parcel_import_id', $import->id)->delete();
        $rowNo = 0;
        $total = array_sum(array_map(fn ($l) => max(0, (int) ($l['featureCount'] ?? 0)), $layers));
        $import->update(['progress' => 0, 'progress_total' => $total]);
        foreach ($layers as $layer) {
            $rowNo = self::stageLayer($import, $input, (string) $layer['name'], $srs, $tables, $rowNo);
        }
        if ($rowNo === 0) {
            throw new RuntimeException('The file has no rows.');
        }
        if (in_array($import->format, ['dxf', 'dwg'], true)) {
            self::labelCadShapes($import);
        }

        $import->update([
            'row_count' => $rowNo,
            'progress' => $rowNo,
            'layers' => self::layerSummary($import),
            'columns' => self::columns($import),
            'detected_srs' => $srs === null ? null : ($import->source_srs ?? $srs),
        ]);
    }

    /**
     * Picks the coordinate system to read from. Returns the GDAL -s_srs to use, or 'file' when the
     * file says itself.
     *
     * @param  list<array<string, mixed>>  $layers
     */
    private static function sourceSrs(ParcelImport $import, array $layers): string
    {
        if ($import->source_srs !== null) {
            return $import->source_srs;
        }
        $field = $layers[0]['geometryFields'][0] ?? [];
        $crs = $field['coordinateSystem'] ?? null;
        if (is_array($crs) && ($crs['wkt'] ?? '') !== '') {
            return 'file';
        }
        if ($import->format === 'geojson' || $import->format === 'kml') {
            return 'EPSG:4326'; // WGS 84 by definition
        }
        [$minX, $minY, $maxX, $maxY] = array_pad($field['extent'] ?? [], 4, null);
        [$w, $s, $e, $n] = self::PH;
        if ($minX !== null && $minX >= $w && $maxX <= $e && $minY >= $s && $maxY <= $n) {
            return 'EPSG:4326';
        }

        throw new RuntimeException('The file does not say which coordinate system it uses'
            .($import->format === 'shapefile' ? ' (no .prj file)' : '')
            .'. Upload it again and choose its coordinate system, for example PRS92 zone 3 for Metro Manila.');
    }

    /** Streams one layer through ogr2ogr into the staging table; returns the last row number. */
    private static function stageLayer(ParcelImport $import, string $input, string $layer, ?string $srs, bool $tables, int $rowNo): int
    {
        $out = tempnam(sys_get_temp_dir(), 'imp').'.geojsonl';
        $args = ['ogr2ogr', '-f', 'GeoJSONSeq', $out, $input, $layer];
        if ($tables) {
            // Every cell as text, the first row as headers, no guessing of geometry columns.
            array_push($args, '-oo', $import->format === 'csv' ? 'AUTODETECT_TYPE=NO' : 'FIELD_TYPES=STRING');
            if ($import->format !== 'csv') {
                array_push($args, '-oo', 'HEADERS=FORCE');
            }
        } else {
            array_push($args, '-t_srs', 'EPSG:4326', '-lco', 'COORDINATE_PRECISION=9');
            if ($srs !== 'file') {
                array_push($args, '-s_srs', (string) $srs);
            }
        }
        $result = Process::timeout(1800)->run($args);
        if (! $result->successful() || ! is_file($out)) {
            @unlink($out);
            throw new RuntimeException('The file could not be read: '.self::gdalError($result->errorOutput()));
        }

        $cad = in_array($import->format, ['dxf', 'dwg'], true);
        $handle = fopen($out, 'r');
        $batch = [];
        try {
            while ($handle !== false && ($line = fgets($handle)) !== false) {
                $feature = json_decode(trim($line, "\x1e\r\n"), true);
                if (! is_array($feature)) {
                    continue;
                }
                $properties = is_array($feature['properties'] ?? null) ? $feature['properties'] : [];
                // A one-layer file (GeoJSON, CSV) names its layer after the temporary file: show the
                // uploaded file's name instead.
                $name = str_starts_with(basename($input), $layer) ? pathinfo($import->original_name, PATHINFO_FILENAME) : $layer;
                if ($cad) {
                    $name = (string) ($properties['Layer'] ?? '0');
                    $properties = array_diff_key($properties, array_flip(self::CAD_NOISE));
                }
                $properties = array_map(fn ($v) => is_scalar($v) ? trim((string) $v) : json_encode($v), $properties);
                $geometry = $feature['geometry'] ?? null;
                $batch[] = [++$rowNo, $name, $properties, is_array($geometry) ? $geometry : null];
                if (count($batch) === self::CHUNK) {
                    self::insert($import, $batch);
                    $batch = [];
                    $import->update(['progress' => $rowNo]);
                }
            }
            self::insert($import, $batch);
        } finally {
            if ($handle !== false) {
                fclose($handle);
            }
            @unlink($out);
        }

        return $rowNo;
    }

    /** @param list<array{int, string, array<string, string|null>, array<string, mixed>|null}> $batch */
    private static function insert(ParcelImport $import, array $batch): void
    {
        if ($batch === []) {
            return;
        }
        $tuples = [];
        $bindings = [];
        foreach ($batch as [$rowNo, $layer, $properties, $geometry]) {
            $tuples[] = '(?, ?, ?, ?, ?::jsonb, ST_SetSRID(ST_GeomFromGeoJSON(?), 4326))';
            array_push($bindings, $import->lgu_id, $import->id, $rowNo, mb_substr($layer, 0, 255), json_encode((object) $properties), $geometry === null ? null : json_encode($geometry));
        }
        DB::insert('insert into parcel_import_rows (lgu_id, parcel_import_id, row_no, layer, attributes, raw) values '.implode(',', $tuples), $bindings);
    }

    /**
     * CAD tax maps write the lot number (or PIN) as text inside each lot. Each closed shape gets
     * the text found inside it as a "Label inside" column, to map like any other column.
     */
    private static function labelCadShapes(ParcelImport $import): void
    {
        DB::update(<<<'SQL'
            update parcel_import_rows r set attributes = r.attributes || jsonb_build_object('Label inside', l.label)
            from (
                select s.id, string_agg(t.attributes->>'Text', ' / ' order by t.row_no) as label
                from parcel_import_rows s
                join parcel_import_rows t on t.parcel_import_id = s.parcel_import_id and GeometryType(t.raw) = 'POINT'
                    and coalesce(t.attributes->>'Text', '') <> '' and t.raw && s.raw
                where s.parcel_import_id = ?
                  and (GeometryType(s.raw) in ('POLYGON', 'MULTIPOLYGON') or (GeometryType(s.raw) = 'LINESTRING' and ST_IsClosed(s.raw) and ST_NPoints(s.raw) >= 4))
                  and ST_Intersects(case when GeometryType(s.raw) = 'LINESTRING' then ST_BuildArea(s.raw) else ST_MakeValid(s.raw) end, t.raw)
                group by s.id
            ) l
            where l.id = r.id
            SQL, [$import->id]);
    }

    /** @return list<array{name: string, rows: int, shapes: int}> */
    private static function layerSummary(ParcelImport $import): array
    {
        return array_map(fn ($r) => ['name' => (string) $r->layer, 'rows' => (int) $r->rows, 'shapes' => (int) $r->shapes], DB::select(<<<'SQL'
            select layer, count(*) as rows,
                   count(*) filter (where GeometryType(raw) in ('POLYGON', 'MULTIPOLYGON')
                                     or (GeometryType(raw) = 'LINESTRING' and ST_IsClosed(raw) and ST_NPoints(raw) >= 4)) as shapes
            from parcel_import_rows where parcel_import_id = ? group by layer order by count(*) desc, layer
            SQL, [$import->id]));
    }

    /**
     * The file's columns, in order, each with up to three example values.
     *
     * @return list<array{name: string, samples: list<string>}>
     */
    private static function columns(ParcelImport $import): array
    {
        $columns = [];
        $rows = DB::table('parcel_import_rows')->where('parcel_import_id', $import->id)->orderBy('row_no')->limit(2000)->pluck('attributes');
        foreach ($rows as $json) {
            foreach (json_decode($json, true) as $name => $value) {
                $columns[$name] ??= [];
                if ($value !== null && $value !== '' && count($columns[$name]) < 3 && ! in_array($value, $columns[$name], true)) {
                    $columns[$name][] = mb_substr((string) $value, 0, 60);
                }
            }
        }

        return array_map(fn ($name, $samples) => ['name' => (string) $name, 'samples' => $samples], array_keys($columns), $columns);
    }

    /** GDAL path for the upload: the file itself, or the first map file inside a zip. */
    private static function input(string $file, string $originalName, string $format): string
    {
        if (strtolower(pathinfo($originalName, PATHINFO_EXTENSION)) !== 'zip') {
            // GDAL picks the driver from the extension, which the temp copy lacks.
            $named = $file.'.'.strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
            if (! is_file($named)) {
                @symlink($file, $named) || copy($file, $named);
            }

            return $format === 'kml' && str_ends_with($named, '.kmz') ? '/vsizip/'.$named : $named;
        }

        $zip = new ZipArchive;
        if ($zip->open($file) !== true) {
            throw new RuntimeException('The zip file could not be opened.');
        }
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = (string) $zip->getNameIndex($i);
        }
        $zip->close();

        $usable = collect($names)->reject(fn ($n) => str_starts_with(basename($n), '.') || str_contains($n, '__MACOSX'));
        $pick = fn (string $suffix) => $usable->first(fn ($n) => str_ends_with(strtolower($n), $suffix));
        $inner = $pick('.shp') ?? $pick('.geojson') ?? $pick('.gpkg') ?? $pick('.kml') ?? $pick('.dxf');
        if ($inner === null) {
            throw new RuntimeException('The zip has no Shapefile (.shp), GeoJSON, GeoPackage, KML or DXF file.');
        }
        if (str_ends_with(strtolower($inner), '.shp')) {
            $base = substr($inner, 0, -4);
            foreach (['.shx', '.dbf'] as $part) {
                if (! in_array($base.$part, $names, true) && ! in_array($base.strtoupper($part), $names, true)) {
                    throw new RuntimeException("The Shapefile is incomplete: {$part} is missing from the zip.");
                }
            }
        }

        return '/vsizip/{'.$file.'}/'.$inner;
    }

    /** @return array<string, mixed> */
    private static function info(string $input): array
    {
        $result = Process::timeout(120)->run(['ogrinfo', '-ro', '-so', '-json', $input]);
        $json = json_decode($result->output(), true);
        if (! $result->successful() || ! is_array($json)) {
            throw new RuntimeException('The file could not be read: '.self::gdalError($result->errorOutput().$result->output()));
        }

        return $json;
    }

    public static function gdalError(string $stderr): string
    {
        $line = collect(explode("\n", $stderr))
            ->first(fn ($l) => str_starts_with(trim($l), 'ERROR') || str_contains($l, 'Unable to open') || str_contains($l, 'not recognized'));
        if ($line === null) {
            return 'it is not a format eTaxMap can read, or it is damaged';
        }
        // Drop GDAL's error number and any server file path from the message.
        $line = preg_replace(['/^\s*(ERROR|FAILURE) \d+:\s*/', '/`?\/vsizip\/\{[^}]*\}\/?|`?\/tmp\/\S+/'], ['', 'the file'], $line) ?? $line;

        return trim($line, " `'.") ?: 'it is not a format eTaxMap can read, or it is damaged';
    }
}
