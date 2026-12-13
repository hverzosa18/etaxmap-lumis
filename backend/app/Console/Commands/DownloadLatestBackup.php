<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use ZipArchive;

/**
 * Fetches the newest backup from object storage and unpacks its database dump, for a restore
 * (docs/backups.md; infra/scripts/test-restore.sh uses it). Prints the dump's path.
 */
class DownloadLatestBackup extends Command
{
    protected $signature = 'backups:download-latest {--to=app/restore : Folder under storage/}';

    protected $description = 'Download and unpack the newest database backup';

    public function handle(): int
    {
        $disk = Storage::disk(config('backup.backup.destination.disks')[0] ?? 'backups');
        $name = (string) config('backup.backup.name');
        $zips = collect($disk->allFiles($name))->filter(fn (string $f) => str_ends_with($f, '.zip'));
        if ($zips->isEmpty()) {
            $this->error("No backups found under \"{$name}/\". Run: php artisan backup:run --only-db");

            return self::FAILURE;
        }
        // Backup names are dates (2026-12-14-02-00-00.zip), so the last in order is the newest.
        $latest = $zips->sort()->last();

        $folder = storage_path((string) $this->option('to'));
        File::deleteDirectory($folder);
        File::ensureDirectoryExists($folder);
        $zipPath = $folder.'/'.basename($latest);
        File::put($zipPath, (string) $disk->get($latest));

        $zip = new ZipArchive;
        if ($zip->open($zipPath) !== true) {
            $this->error("{$latest} is not a readable zip file.");

            return self::FAILURE;
        }
        $password = config('backup.backup.password');
        if (is_string($password) && $password !== '') {
            $zip->setPassword($password);
        }
        $extracted = $zip->extractTo($folder);
        $zip->close();
        $dump = collect(File::allFiles($folder))->first(fn ($f) => str_ends_with($f->getFilename(), '.sql.gz') || str_ends_with($f->getFilename(), '.sql'));
        if (! $extracted || $dump === null) {
            $this->error("Could not unpack a database dump from {$latest}. Is BACKUP_ARCHIVE_PASSWORD the one it was made with?");

            return self::FAILURE;
        }

        $this->components->info("Backup {$latest} (".round($disk->size($latest) / 1024).' KB)');
        $this->line(str_replace(base_path().'/', '', $dump->getPathname()));

        return self::SUCCESS;
    }
}
