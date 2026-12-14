<?php

namespace App\Console\Commands;

use App\Domain\Gis\BarangayOutlineTracer;
use App\Models\Lgu;
use Illuminate\Console\Command;

/** Provisional barangay outlines drawn from parcels; an uploaded boundary file replaces them. */
class TraceBarangayOutlines extends Command
{
    protected $signature = 'barangays:trace-outlines
        {--lgu=1381400000 : PSGC code of the LGU}
        {--replace : Trace again barangays that already have a traced outline (uploaded ones are always kept)}
        {--dry-run : Report what would be traced, change nothing}';

    protected $description = 'Draw provisional barangay outlines from the LGU\'s parcels';

    public function handle(): int
    {
        $lgu = Lgu::where('psgc_code', (string) $this->option('lgu'))->first();
        if ($lgu === null) {
            $this->error('No LGU has PSGC code '.$this->option('lgu').'.');

            return self::FAILURE;
        }
        $dry = (bool) $this->option('dry-run');
        $result = BarangayOutlineTracer::run($lgu, (bool) $this->option('replace'), $dry);

        $this->components->info(($dry ? 'DRY RUN, nothing was saved. ' : '').sprintf(
            '%d barangay outlines %s for %s. The city covers %s ha.',
            count($result['traced']), $dry ? 'would be traced' : 'traced', $lgu->name, number_format($result['city_hectares'], 1),
        ));
        if ($result['traced'] !== []) {
            $this->table(['Barangay', 'Hectares', 'Pieces'], array_map(fn ($t) => [$t['name'], number_format($t['hectares'], 1), $t['parts']], $result['traced']));
        }
        foreach ($result['skipped'] as $line) {
            $this->line("  Skipped: {$line}");
        }
        $this->line('Traced outlines are provisional. Upload the official boundary file under LGU Settings → Barangays to replace them.');

        return self::SUCCESS;
    }
}
