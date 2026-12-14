<?php

namespace App\Domain\Gis;

use App\Domain\Imports\ImportReader;
use App\Models\MapScan;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use ZipArchive;

/**
 * Cuts a georeferenced scan into map tiles (plan Day 48): gdalwarp to Web Mercator with a
 * transparent edge, gdal2tiles from a few zoom levels out down to the scan's own detail, and each
 * tile copied to object storage.
 */
class ScanTiler
{
    /** Images a zip may hold, and the world files that place them on the map. */
    private const IMAGES = ['tif', 'tiff', 'jpg', 'jpeg', 'png'];

    private const WORLD_FILES = ['tfw', 'tifw', 'tiffw', 'jgw', 'jpgw', 'jpegw', 'pgw', 'pngw', 'wld'];

    /** Deepest zoom made: about 7 cm a pixel, far past any scanned tax map sheet. */
    private const MAX_ZOOM = 21;

    /** Zoom levels made below the scan's own detail, so it still shows when zoomed out. */
    private const LEVELS_OUT = 5;

    public function __construct(private MapScan $scan) {}

    /** Tiles the downloaded upload at $file, working in $dir; stores the tiles and fills in the scan. */
    public function run(string $file, string $dir): void
    {
        $input = $this->input($file, $dir);
        $info = $this->info($input);
        if (! isset($info['geoTransform']) || $info['geoTransform'] === [0, 1, 0, 0, 0, 1]) {
            throw new RuntimeException('The image has no position on the map. Upload a GeoTIFF, or zip the image with its world file (.tfw, .jgw or .pgw).');
        }
        $hasSrs = ! empty($info['coordinateSystem']['wkt'] ?? null);
        if (! $hasSrs && $this->scan->source_srs === null) {
            throw new RuntimeException('The image does not say which coordinate system it uses. Upload it again and choose one (Metro Manila maps are usually PRS92 zone 3).');
        }

        // A paletted image (one band with a colour table) is expanded so it can get a transparent edge.
        $bands = $info['bands'] ?? [];
        if (count($bands) === 1 && isset($bands[0]['colorTable'])) {
            $this->gdal(['gdal_translate', '-q', '-of', 'VRT', '-expand', 'rgb', $input, "{$dir}/expanded.vrt"]);
            $input = "{$dir}/expanded.vrt";
        }
        $warped = "{$dir}/warped.tif";
        $warp = ['gdalwarp', '-q', '-t_srs', 'EPSG:3857', '-dstalpha', '-r', 'bilinear', '-of', 'GTiff', '-co', 'TILED=YES', '-co', 'BIGTIFF=IF_SAFER'];
        if ($this->scan->source_srs !== null) {
            array_push($warp, '-s_srs', $this->scan->source_srs);
        }
        $this->gdal([...$warp, $input, $warped], 1800);

        $out = $this->info($warped);
        $extent = $out['wgs84Extent']['coordinates'][0] ?? null;
        if (! is_array($extent)) {
            throw new RuntimeException('The image could not be placed on the map.');
        }
        $lngs = array_column($extent, 0);
        $lats = array_column($extent, 1);
        $bounds = [min($lngs), min($lats), max($lngs), max($lats)];
        [$w, $s, $e, $n] = ImportReader::PH;
        if ($bounds[0] < $w || $bounds[2] > $e || $bounds[1] < $s || $bounds[3] > $n) {
            throw new RuntimeException('The image lands outside the Philippines. Check the coordinate system'.($hasSrs ? ' in the file.' : ' you chose.'));
        }

        // The scan's own detail: the zoom whose pixel is no larger than the image's pixel.
        $metresPerPixel = abs((float) ($out['geoTransform'][1] ?? 1));
        $native = (int) ceil(log(156543.03392804 / max($metresPerPixel, 0.01), 2));
        $maxZoom = max(12, min(self::MAX_ZOOM, $native));
        $minZoom = max(10, $maxZoom - self::LEVELS_OUT);

        $tiles = "{$dir}/tiles";
        $this->gdal(['gdal2tiles.py', '--xyz', '-w', 'none', '-q', '--processes=2', '-z', "{$minZoom}-{$maxZoom}", $warped, $tiles], 3600);

        $count = 0;
        $prefix = $this->scan->tilePrefix();
        $disk = Storage::disk('s3');
        foreach (glob("{$tiles}/*/*/*.png") ?: [] as $tile) {
            $relative = substr($tile, strlen($tiles) + 1);
            $stream = fopen($tile, 'r');
            if ($stream === false || ! $disk->writeStream("{$prefix}/{$relative}", $stream)) {
                throw new RuntimeException('The tiles could not be saved to storage.');
            }
            $count++;
        }
        if ($count === 0) {
            throw new RuntimeException('No map tiles could be made from this image.');
        }
        $this->scan->fill(['bounds' => $bounds, 'min_zoom' => $minZoom, 'max_zoom' => $maxZoom, 'tile_count' => $count]);
    }

    /** The GDAL path of the image: the file itself, or the image inside the zip. */
    private function input(string $file, string $dir): string
    {
        $extension = strtolower(pathinfo($this->scan->original_name, PATHINFO_EXTENSION));
        if ($extension !== 'zip') {
            $named = "{$dir}/scan.{$extension}";
            copy($file, $named);

            return $named;
        }
        // GDAL reads inside a zip only when the name ends in .zip.
        $archive = "{$dir}/scan.zip";
        copy($file, $archive);
        $zip = new ZipArchive;
        if ($zip->open($archive) !== true) {
            throw new RuntimeException('The zip file could not be opened.');
        }
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if (! str_contains($name, '__MACOSX') && ! str_starts_with(basename($name), '.')) {
                $names[] = $name;
            }
        }
        $zip->close();
        $image = collect($names)->first(fn ($n) => in_array(strtolower(pathinfo($n, PATHINFO_EXTENSION)), self::IMAGES, true));
        if ($image === null) {
            throw new RuntimeException('The zip has no image (.tif, .jpg or .png).');
        }
        $base = strtolower(substr($image, 0, -strlen(pathinfo($image, PATHINFO_EXTENSION)) - 1));
        $located = str_ends_with(strtolower($image), '.tif') || str_ends_with(strtolower($image), '.tiff') || collect($names)->contains(
            fn ($n) => strtolower(substr($n, 0, strlen($base) + 1)) === $base.'.'
                && (in_array(strtolower(pathinfo($n, PATHINFO_EXTENSION)), self::WORLD_FILES, true) || str_ends_with(strtolower($n), '.aux.xml')),
        );
        if (! $located) {
            throw new RuntimeException('The zip has '.basename($image).' but not its world file (for example '.basename($base).'.jgw), so it cannot be placed on the map.');
        }

        return '/vsizip/'.$archive.'/'.$image;
    }

    /** @return array<string, mixed> */
    private function info(string $input): array
    {
        $result = Process::timeout(120)->run(['gdalinfo', '-json', $input]);
        if ($result->failed()) {
            throw new RuntimeException('The image could not be read: '.ImportReader::gdalError($result->errorOutput()).'.');
        }
        $info = json_decode($result->output(), true);

        return is_array($info) ? $info : [];
    }

    /** @param  list<string>  $command */
    private function gdal(array $command, int $timeout = 600): void
    {
        $result = Process::timeout($timeout)->run($command);
        if ($result->failed()) {
            throw new RuntimeException('The image could not be processed: '.ImportReader::gdalError($result->errorOutput()).'.');
        }
    }
}
