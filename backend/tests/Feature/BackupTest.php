<?php

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

/* Plan Day 28: nightly backups and getting one back. */

it('schedules the backup every night, with clean-up before and a check after', function () {
    $events = collect(app(Schedule::class)->events())->mapWithKeys(fn ($e) => [trim(preg_replace('/^.*artisan.? /', '', $e->command), "'") => $e->expression]);

    expect($events->get('backup:run --only-db'))->toBe('0 2 * * *')
        ->and($events->get('backup:clean'))->toBe('30 1 * * *')
        ->and($events->get('backup:monitor'))->toBe('0 7 * * *');
});

it('backs up the database only, compressed, to the backups bucket', function () {
    expect(config('backup.backup.source.files.include'))->toBe([])
        ->and(config('backup.backup.source.databases'))->toBe(['pgsql'])
        ->and(config('backup.backup.destination.disks'))->toBe(['backups'])
        ->and(config('filesystems.disks.backups.bucket'))->toBe('etaxmap-backups');
});

it('downloads and unpacks the newest backup, even when encrypted', function () {
    Storage::fake('backups');
    config(['backup.backup.password' => 'test-archive-password']);
    $make = function (string $name, string $sql) {
        $path = sys_get_temp_dir()."/{$name}";
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('db-dumps/postgresql-etaxmap.sql.gz', gzencode($sql));
        $zip->setEncryptionName('db-dumps/postgresql-etaxmap.sql.gz', ZipArchive::EM_AES_256, 'test-archive-password');
        $zip->close();
        Storage::disk('backups')->put("etaxmap/{$name}", file_get_contents($path));
    };
    $make('2026-12-12-02-00-00.zip', 'select 1;');
    $make('2026-12-13-02-00-00.zip', 'select 2;');

    $this->artisan('backups:download-latest', ['--to' => 'framework/testing/restore'])
        ->expectsOutputToContain('2026-12-13-02-00-00.zip')
        ->expectsOutputToContain('db-dumps/postgresql-etaxmap.sql.gz')
        ->assertSuccessful();
    expect(gzdecode(File::get(storage_path('framework/testing/restore/db-dumps/postgresql-etaxmap.sql.gz'))))->toBe('select 2;');

    config(['backup.backup.password' => 'wrong']);
    $this->artisan('backups:download-latest', ['--to' => 'framework/testing/restore'])->assertFailed();

    File::deleteDirectory(storage_path('framework/testing/restore'));
});

it('says so when there is no backup yet', function () {
    Storage::fake('backups');
    $this->artisan('backups:download-latest')->expectsOutputToContain('No backups found')->assertFailed();
});
