<?php

namespace App\Console\Commands;

use App\Domain\Pins\PinCodeLearner;
use App\Domain\Pins\PinGenerator;
use App\Models\Lgu;
use Illuminate\Console\Command;

/** The fixed PIN segments of each barangay, read from the PINs the LGU already has (plan Day 38). */
class LearnPinCodes extends Command
{
    protected $signature = 'pins:learn-codes
        {--lgu=1381400000 : PSGC code of the LGU}
        {--replace : Overwrite codes already set}
        {--dry-run : Report what would be set, change nothing}';

    protected $description = 'Set barangay and LGU PIN codes from existing PINs';

    public function handle(): int
    {
        $lgu = Lgu::where('psgc_code', (string) $this->option('lgu'))->first();
        if ($lgu === null) {
            $this->error('No LGU has PSGC code '.$this->option('lgu').'.');

            return self::FAILURE;
        }
        $dry = (bool) $this->option('dry-run');
        $result = PinCodeLearner::learn($lgu, (bool) $this->option('replace'), $dry);

        if ($result['barangays'] === [] && $result['lgu'] === []) {
            $this->warn('No PINs in the LGU\'s format to learn from.');

            return self::SUCCESS;
        }
        $this->components->info(($dry ? 'DRY RUN, nothing was saved. ' : '').'PIN codes for '.$lgu->name.'.');
        foreach ($result['lgu'] as $key => $code) {
            $this->line('  Whole LGU: '.PinGenerator::label($key)." {$code}");
        }
        $keys = array_values(array_diff($result['keys'], array_keys($result['lgu'])));
        $this->table(['Barangay', ...array_map(fn ($k) => ucfirst(PinGenerator::label($k)), $keys), 'PINs'],
            array_map(fn ($b) => [$b['name'], ...array_map(fn ($k) => $b['codes'][$k] ?? '—', $keys), $b['pins']], $result['barangays']));

        return self::SUCCESS;
    }
}
