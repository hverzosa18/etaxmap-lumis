<?php

namespace App\Console\Commands;

use App\Domain\Gis\SectionTracer;
use App\Models\Lgu;
use Illuminate\Console\Command;

/** Tax map sections from the parcels' section numbers, with provisional outlines (plan Day 39). */
class TraceSections extends Command
{
    protected $signature = 'sections:trace
        {--lgu=1381400000 : PSGC code of the LGU}
        {--replace : Trace again sections whose outline was traced before (drawn ones are always kept)}
        {--dry-run : Report what would change, change nothing}';

    protected $description = 'Create tax map sections from the parcels\' section numbers and trace their outlines';

    public function handle(): int
    {
        $lgu = Lgu::where('psgc_code', (string) $this->option('lgu'))->first();
        if ($lgu === null) {
            $this->error('No LGU has PSGC code '.$this->option('lgu').'.');

            return self::FAILURE;
        }
        $dry = (bool) $this->option('dry-run');
        $result = SectionTracer::run($lgu, (bool) $this->option('replace'), $dry);

        $this->components->info(($dry ? 'DRY RUN, nothing was saved. ' : '').sprintf(
            '%s: %d new sections, %d outlines %s, %d kept as they were.',
            $lgu->name, $result['created'], $result['traced'], $dry ? 'would be traced' : 'traced', $result['kept'],
        ));
        if ($result['without_outline'] !== []) {
            $this->line('  No outline yet for sections in: '.implode(', ', $result['without_outline']).' (the barangay has no boundary).');
        }

        return self::SUCCESS;
    }
}
