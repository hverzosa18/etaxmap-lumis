<?php

namespace App\Console\Commands;

use App\Domain\Parcels\LegacyGisImport;
use App\Models\Lgu;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Imports parcels from the earlier GIS app's database dump (docs/legacy-import.md).
 *
 *   php artisan parcels:import-legacy storage/app/imports/gis-app-backup.sql --dry-run
 *   php artisan parcels:import-legacy storage/app/imports/gis-app-backup.sql
 */
class ImportLegacyParcels extends Command
{
    protected $signature = 'parcels:import-legacy
        {dump : The .sql file made by pg_dump of the old GIS app}
        {--table=san_juan_maps_09_27 : The parcel table in the dump}
        {--lgu=1381400000 : PSGC code of the LGU to import into}
        {--source-srid=3857 : Coordinate system of the old shapes}
        {--dry-run : Do everything, report, then undo it}
        {--replace : Replace parcels imported from this table before}
        {--force : With --replace, also replace imported parcels edited since}';

    protected $description = 'Import parcels from the old GIS app database dump';

    public function handle(): int
    {
        $lgu = Lgu::where('psgc_code', (string) $this->option('lgu'))->first();
        if ($lgu === null) {
            $this->error('No LGU has PSGC code '.$this->option('lgu').'.');

            return self::FAILURE;
        }
        $dump = (string) $this->argument('dump');
        $path = is_file($dump) ? $dump : base_path($dump);
        $dry = (bool) $this->option('dry-run');

        $started = microtime(true);
        try {
            $report = (new LegacyGisImport($lgu, (string) $this->option('table'), (int) $this->option('source-srid')))
                ->run($path, $dry, (bool) $this->option('replace'), (bool) $this->option('force'));
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $c = $report['counts'];

        $this->newLine();
        $this->components->info(($dry ? 'DRY RUN, nothing was saved. ' : '').sprintf(
            '%s: %s of %s old parcels %s into %s in %.1f s.',
            $this->option('table'), number_format($c['imported']), number_format($c['rows']),
            $dry ? 'would be imported' : 'imported', $lgu->name, microtime(true) - $started,
        ));
        $this->table(['', 'Parcels'], [
            ['With a PIN', number_format($c['with_pin'])],
            ['  PIN padded to the format (e.g. …-01-09 → …-01-009)', number_format($c['pin_padded'])],
            ['Without a PIN (draft): shared a PIN with another parcel', number_format($c['pin_shared'])],
            ['Without a PIN (draft): PIN already used in this system', number_format($c['pin_taken'])],
            ['Without a PIN (draft): PIN did not fit the format', number_format($c['pin_unusable'])],
            ['Skipped: exact copy of another row', number_format($c['exact_copies_skipped'])],
            ['Skipped: no shape', number_format($c['no_shape'])],
            ['Skipped: outside the Philippines', number_format($c['outside_philippines'])],
            ['Shapes repaired (self-intersections)', number_format($c['shape_repaired'])],
            ['Pairs overlapping by more than 1 m²', number_format($c['overlapping_pairs'])],
            ['Earlier import replaced', number_format($c['replaced'])],
        ]);
        $this->table(['Barangay', 'Parcels'], collect($report['by_barangay'])->map(fn ($n, $name) => [$name, number_format($n)])->values()->all());
        foreach (array_slice($report['problems'], 0, 20) as $problem) {
            $this->warn($problem);
        }
        $this->line('Every imported parcel is <comment>Not classified</comment>: the old system had no land class. Parcels without a PIN carry a remark saying why.');

        return self::SUCCESS;
    }
}
