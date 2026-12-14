<?php

namespace App\Console\Commands;

use App\Models\ParcelExport;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/** Removes parcel exports older than a week, with their files (plan Day 46). Run daily. */
class PruneParcelExports extends Command
{
    protected $signature = 'exports:prune';

    protected $description = 'Delete parcel exports older than a week, with their files';

    public function handle(): int
    {
        $removed = 0;
        ParcelExport::withoutGlobalScopes()->where('created_at', '<', now()->subDays(ParcelExport::KEEP_DAYS))
            ->each(function (ParcelExport $export) use (&$removed) {
                if ($export->path !== null) {
                    Storage::disk('s3')->delete($export->path);
                }
                $export->delete();
                $removed++;
            });
        $this->info("Removed {$removed} old exports.");

        return self::SUCCESS;
    }
}
