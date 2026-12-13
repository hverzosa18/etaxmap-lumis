<?php

namespace App\Jobs;

use App\Domain\Barangays\BoundaryFileReader;
use App\Domain\Barangays\BoundaryMatcher;
use App\Jobs\Middleware\ActAsLgu;
use App\Models\Barangay;
use App\Models\BoundaryImport;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Reads an uploaded boundary file into the staging table and suggests matches (plan Day 14).
 * Runs as the upload's LGU under row-level security.
 */
class ProcessBoundaryImport implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(public int $importId, public int $lguId) {}

    /** @return list<object> */
    public function middleware(): array
    {
        return [new ActAsLgu($this->lguId)];
    }

    public function handle(): void
    {
        $import = BoundaryImport::findOrFail($this->importId);
        $import->update(['status' => BoundaryImport::PROCESSING, 'error' => null]);
        $local = tempnam(sys_get_temp_dir(), 'upl');

        try {
            $stream = Storage::disk('s3')->readStream($import->path);
            if (! is_resource($stream)) {
                throw new RuntimeException('The uploaded file could not be found in storage.');
            }
            file_put_contents($local, $stream);
            $read = BoundaryFileReader::read($local, $import->original_name, $import->source_srs);

            $matcher = new BoundaryMatcher(Barangay::orderBy('name')->get());
            $kept = 0;
            $skipped = 0;

            DB::transaction(function () use ($read, $import, $matcher, &$kept, &$skipped) {
                $import->features()->delete();
                foreach ($read['features'] as $feature) {
                    $geometry = $feature['geometry'] ?? null;
                    if (! is_array($geometry) || ! in_array($geometry['type'] ?? null, ['Polygon', 'MultiPolygon'], true)) {
                        $skipped++;

                        continue;
                    }
                    $properties = is_array($feature['properties'] ?? null) ? $feature['properties'] : [];
                    [$barangayId, $method] = $matcher->match($properties);

                    DB::insert(<<<'SQL'
                        INSERT INTO boundary_import_features
                            (lgu_id, boundary_import_id, label, properties, geom, area_sqm, barangay_id, match_method)
                        SELECT ?, ?, ?, ?::jsonb, g, ST_Area(g::geography), ?, ?
                        FROM (SELECT ST_Multi(ST_CollectionExtract(ST_MakeValid(ST_SetSRID(ST_GeomFromGeoJSON(?), 4326)), 3)) AS g) s
                        WHERE NOT ST_IsEmpty(g)
                        SQL, [
                        $import->lgu_id, $import->id, BoundaryMatcher::label($properties), json_encode((object) $properties),
                        $barangayId, $method, json_encode($geometry),
                    ]);
                    $kept++;
                }
            });

            if ($kept === 0) {
                throw new RuntimeException('The file has no polygons. Barangay boundaries must be polygon shapes.');
            }
            $import->update(['status' => BoundaryImport::READY, 'feature_count' => $kept, 'skipped_count' => $skipped]);
        } catch (RuntimeException $e) {
            $import->update(['status' => BoundaryImport::FAILED, 'error' => $e->getMessage()]);
        } catch (Throwable $e) {
            Log::error('Boundary import failed', ['import' => $import->id, 'exception' => $e]);
            $import->update(['status' => BoundaryImport::FAILED, 'error' => 'Something went wrong while reading the file. The error has been logged.']);
        } finally {
            @unlink($local);
        }
    }
}
