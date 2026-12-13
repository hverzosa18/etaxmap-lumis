<?php

namespace App\Domain\Barangays;

use Illuminate\Support\Facades\Process;
use RuntimeException;
use ZipArchive;

/**
 * Turns an uploaded Shapefile (zip) or GeoJSON into WGS 84 GeoJSON with GDAL's ogr2ogr:
 * reprojected (including PRS92 and Luzon 1911 when the file says so), multi-polygons, invalid
 * shapes repaired. Errors are worded for the person who uploaded the file.
 */
final class BoundaryFileReader
{
    /**
     * @return array{features: list<array<string, mixed>>, layer: string}
     */
    public static function read(string $file, string $originalName, ?string $sourceSrs): array
    {
        $input = self::input($file, $originalName);
        $layer = self::firstLayer($input);

        if ($sourceSrs === null && ! self::hasSrs($input, $layer)) {
            throw new RuntimeException('The file has no coordinate system (no .prj file). Upload it again and choose its coordinate system.');
        }

        $out = tempnam(sys_get_temp_dir(), 'bnd').'.geojson';
        $args = ['ogr2ogr', '-f', 'GeoJSON', $out, $input, $layer, '-t_srs', 'EPSG:4326', '-nlt', 'PROMOTE_TO_MULTI', '-makevalid', '-lco', 'RFC7946=YES'];
        if ($sourceSrs !== null) {
            array_push($args, '-s_srs', $sourceSrs);
        }
        $result = Process::timeout(300)->run($args);
        if (! $result->successful() || ! is_file($out)) {
            throw new RuntimeException('The file could not be read as map data: '.self::gdalError($result->errorOutput()));
        }

        $json = json_decode((string) file_get_contents($out), true);
        @unlink($out);
        if (! is_array($json) || ! isset($json['features']) || ! is_array($json['features'])) {
            throw new RuntimeException('The file contains no map features.');
        }

        return ['features' => array_values($json['features']), 'layer' => $layer];
    }

    /** GDAL path for the upload: a GeoJSON file, or the first .shp/.geojson inside a zip. */
    private static function input(string $file, string $originalName): string
    {
        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if (in_array($ext, ['geojson', 'json'], true)) {
            return $file;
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

        $pick = fn (string $suffix) => collect($names)
            ->reject(fn ($n) => str_starts_with(basename($n), '.') || str_contains($n, '__MACOSX'))
            ->first(fn ($n) => str_ends_with(strtolower($n), $suffix));
        $inner = $pick('.shp') ?? $pick('.geojson') ?? $pick('.json');
        if ($inner === null) {
            throw new RuntimeException('The zip has no .shp or .geojson file.');
        }
        if (str_ends_with(strtolower($inner), '.shp')) {
            $base = substr($inner, 0, -4);
            foreach (['.shx', '.dbf'] as $part) {
                if (! in_array($base.$part, $names, true) && ! in_array($base.strtoupper($part), $names, true)) {
                    throw new RuntimeException("The Shapefile is incomplete: {$part} is missing from the zip.");
                }
            }
        }

        // The {} form lets GDAL open the zip although the temp file has no .zip extension.
        return '/vsizip/{'.$file.'}/'.$inner;
    }

    private static function firstLayer(string $input): string
    {
        $result = Process::timeout(60)->run(['ogrinfo', '-ro', '-q', $input]);
        if (! $result->successful() || ! preg_match('/^\s*1:\s+(.+?)(?:\s+\([^)]*\))?\s*$/m', $result->output(), $m)) {
            throw new RuntimeException('The file could not be read as map data: '.self::gdalError($result->errorOutput().$result->output()));
        }

        return trim($m[1]);
    }

    private static function hasSrs(string $input, string $layer): bool
    {
        $result = Process::timeout(60)->run(['ogrinfo', '-ro', '-so', $input, $layer]);

        // GeoJSON is WGS 84 by definition; for others GDAL prints the layer's SRS WKT.
        return str_contains($result->output(), 'GeoJSON') || ! preg_match('/Layer SRS WKT:\s*\(unknown\)/', $result->output());
    }

    private static function gdalError(string $stderr): string
    {
        $line = collect(explode("\n", $stderr))
            ->first(fn ($l) => str_starts_with(trim($l), 'ERROR') || str_contains($l, 'Unable to open'));
        if ($line === null) {
            return 'unknown error';
        }
        // Drop GDAL's error number and any server file path from the message.
        $line = preg_replace(['/^\s*ERROR \d+:\s*/', '/`?\/vsizip\/\{[^}]*\}\/?|`?\/tmp\/\S+/'], ['', ''], $line) ?? $line;

        return trim($line, " `'.") ?: 'unknown error';
    }
}
