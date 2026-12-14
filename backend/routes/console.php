<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Nightly database backup to object storage (plan Day 28), run by the scheduler container.
// Old backups are thinned out first (config/backup.php "cleanup"), and the morning check
// emails BACKUP_NOTIFY_EMAIL if last night's backup is missing.
Schedule::command('backup:clean')->dailyAt('01:30')->timezone('Asia/Manila')->onOneServer();
Schedule::command('backup:run --only-db')->dailyAt('02:00')->timezone('Asia/Manila')->onOneServer();
Schedule::command('backup:monitor')->dailyAt('07:00')->timezone('Asia/Manila')->onOneServer();
// Parcel exports are kept a week (plan Day 46).
Schedule::command('exports:prune')->dailyAt('03:00')->timezone('Asia/Manila')->onOneServer();
