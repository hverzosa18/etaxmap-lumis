<?php

namespace App\Console\Commands;

use App\Domain\Parcels\FakeParcelGenerator;
use App\Models\Lgu;
use Illuminate\Console\Command;

/** Fake parcels for performance testing (plan Day 20). Development and testing only. */
class FakeParcels extends Command
{
    protected $signature = 'parcels:fake
        {lgu=1381400000 : The LGU\'s 10-digit PSGC code}
        {--count=2000 : How many parcels}
        {--remove : Only remove the fake barangay, its parcels and owners}';

    protected $description = 'Create (or replace) a test barangay full of fake parcels, for performance testing';

    public function handle(): int
    {
        if (app()->isProduction()) {
            $this->error('Fake parcels are for development and testing only.');

            return self::FAILURE;
        }
        $lgu = Lgu::where('psgc_code', $this->argument('lgu'))->first();
        if (! $lgu) {
            $this->error('No LGU with that PSGC code.');

            return self::FAILURE;
        }
        if ($this->option('remove')) {
            FakeParcelGenerator::removeFrom($lgu);
            $this->info('Removed the fake barangay and its parcels.');

            return self::SUCCESS;
        }

        $count = max(1, min(100000, (int) $this->option('count')));
        $started = microtime(true);
        $result = FakeParcelGenerator::run($lgu, $count);
        $this->info(sprintf('%s: created %d parcels and %d owners in "%s" in %.1f s.',
            $lgu->name, $result['parcels'], $result['owners'], FakeParcelGenerator::BARANGAY_NAME, microtime(true) - $started));
        $this->line(sprintf('They are around %.5f, %.5f (lng, lat). Remove them with: php artisan parcels:fake --remove', ...$result['origin']));

        return self::SUCCESS;
    }
}
