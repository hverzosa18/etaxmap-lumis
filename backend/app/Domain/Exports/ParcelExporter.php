<?php

namespace App\Domain\Exports;

use App\Domain\Lgus\LguConfig;
use App\Domain\Parcels\ParcelListQuery;
use App\Models\Lgu;
use App\Models\Parcel;
use App\Models\ParcelExport;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use RuntimeException;
use ZipArchive;

/**
 * Writes the filtered parcel list to a file (plan Day 46): PHP streams the parcels as GeoJSON
 * lines (the database applies the same filters, and row-level security, as the Parcels page),
 * then ogr2ogr turns them into the chosen format.
 */
class ParcelExporter
{
    /** Column names fit the Shapefile limit of 10 characters, and read back on import. */
    private const ASSESS = ['draft' => 'Draft', 'unassessed' => 'Unassessed', 'for_appraisal' => 'For appraisal', 'assessed' => 'Assessed'];

    private const TAX = ['paid' => 'Paid', 'unpaid' => 'Unpaid', 'delinquent' => 'Delinquent'];

    public function __construct(private ParcelExport $export) {}

    /** Builds the file in a temporary folder; returns its path. The caller removes the folder. */
    public function run(string $dir): string
    {
        $lines = "{$dir}/parcels.geojsonl";
        $count = $this->writeLines($lines);
        if ($count === 0) {
            throw new RuntimeException('No parcels match these filters, so there is nothing to export.');
        }
        $this->export->row_count = $count;

        [, $extension] = ParcelExport::FORMATS[$this->export->format];
        $out = "{$dir}/out.{$extension}";
        $args = match ($this->export->format) {
            'geojson' => ['-f', 'GeoJSON', $out, $lines, '-nln', 'parcels', '-lco', 'RFC7946=YES', '-lco', 'COORDINATE_PRECISION=8'],
            'shapefile' => ['-f', 'ESRI Shapefile', "{$dir}/shp/parcels.shp", $lines, '-nln', 'parcels', '-nlt', 'MULTIPOLYGON', '-lco', 'ENCODING=UTF-8'],
            'kml' => ['-f', 'KML', $out, $lines, '-nln', 'Parcels', '-dsco', 'NameField=PIN'],
            'csv' => ['-f', 'CSV', $out, $lines, '-lco', 'WRITE_BOM=YES'],
            default => ['-f', 'XLSX', $out, $lines, '-nln', 'Parcels'],
        };
        if ($this->export->format === 'shapefile') {
            mkdir("{$dir}/shp");
        }
        $result = Process::timeout(1200)->run(['ogr2ogr', ...$args]);
        if ($result->failed()) {
            throw new RuntimeException('The file could not be written: '.Str::limit(trim($result->errorOutput()), 300));
        }
        if ($this->export->format === 'shapefile') {
            $zip = new ZipArchive;
            $zip->open($out, ZipArchive::CREATE | ZipArchive::OVERWRITE);
            foreach (glob("{$dir}/shp/parcels.*") ?: [] as $part) {
                $zip->addFile($part, basename($part));
            }
            $zip->close();
        }

        return $out;
    }

    /** A file name such as san-juan-parcels-20261214-1320.zip. */
    public static function fileName(ParcelExport $export, ?Lgu $lgu): string
    {
        $name = Str::slug(preg_replace('/^(city|municipality) of /i', '', $lgu->name ?? 'lgu') ?? 'lgu');

        return "{$name}-parcels-".now('Asia/Manila')->format('Ymd-Hi').'.'.ParcelExport::FORMATS[$export->format][1];
    }

    /** Streams the parcels into GeoJSON lines; returns how many. */
    private function writeLines(string $path): int
    {
        /** @var list<array{code: string, name: string}> $classList */
        $classList = LguConfig::resolve(Lgu::find($this->export->lgu_id)?->config)['classifications'];
        $classes = array_column($classList, 'name', 'code');
        $withTax = $this->export->with_tax;
        $handle = fopen($path, 'w');
        if ($handle === false) {
            throw new RuntimeException('A temporary file could not be written.');
        }
        $count = 0;
        try {
            // KML is for viewing shapes (Google Earth): parcels without one are left out.
            $filters = $this->export->format === 'kml' ? [...$this->export->filters, 'has_geometry' => 'true'] : $this->export->filters;
            $query = ParcelListQuery::build($withTax, $filters)
                ->select(['parcels.id', 'pin', 'barangay_id', 'section', 'lot_no', 'block_no', 'survey_no', 'title_no', 'owner_id',
                    'classification', 'assessment_status', 'tax_status', 'titled_area_sqm', 'area_sqm', 'remarks', 'parcels.updated_at'])
                ->selectRaw('ST_AsGeoJSON(parcels.geom, 8) as shape')
                ->with(['owner:id,name', 'barangay:id,name']);

            /** @var Parcel $p */
            foreach ($query->lazyById(1000, 'parcels.id', 'id') as $p) {
                $properties = [
                    'PIN' => $p->pin,
                    'BARANGAY' => $p->barangay?->name,
                    'SECTION' => $p->section,
                    'LOT_NO' => $p->lot_no,
                    'BLOCK_NO' => $p->block_no,
                    'SURVEY_NO' => $p->survey_no,
                    'TITLE_NO' => $p->title_no,
                    'OWNER' => $p->owner?->name,
                    'CLASS' => $p->classification,
                    'CLASS_NAME' => $p->classification === null ? null : ($classes[$p->classification] ?? null),
                    'ASSESS' => self::ASSESS[$p->assessment_status] ?? $p->assessment_status,
                ];
                if ($withTax) {
                    $properties['TAX_STATUS'] = $p->tax_status === null ? null : (self::TAX[$p->tax_status] ?? $p->tax_status);
                }
                $properties += [
                    'TITLED_M2' => $p->titled_area_sqm === null ? null : round((float) $p->titled_area_sqm, 2),
                    'AREA_M2' => $p->area_sqm === null ? null : round((float) $p->area_sqm, 2),
                    'REMARKS' => $p->remarks,
                    'UPDATED' => $p->updated_at?->timezone('Asia/Manila')->format('Y-m-d'),
                ];
                $shape = $p->getAttribute('shape');
                fwrite($handle, '{"type":"Feature","properties":'.json_encode($properties, JSON_UNESCAPED_UNICODE)
                    .',"geometry":'.(is_string($shape) ? $shape : 'null')."}\n");
                $count++;
            }
        } finally {
            fclose($handle);
        }

        return $count;
    }
}
