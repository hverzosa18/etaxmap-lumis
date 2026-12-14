<?php

namespace App\Jobs;

use App\Domain\Gis\ScanTiler;
use App\Jobs\Middleware\ActAsLgu;
use App\Models\MapScan;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/** Turns an uploaded scan into map tiles (plan Day 48). Runs as the LGU. */
class ProcessMapScan implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 3600;

    public function __construct(public int $scanId, public int $lguId) {}

    /** @return list<object> */
    public function middleware(): array
    {
        return [new ActAsLgu($this->lguId)];
    }

    public function handle(): void
    {
        $scan = MapScan::findOrFail($this->scanId);
        $scan->update(['status' => MapScan::PROCESSING, 'error' => null]);
        $dir = sys_get_temp_dir().'/scan-'.$scan->id.'-'.Str::random(8);
        mkdir($dir);

        try {
            $stream = Storage::disk('s3')->readStream($scan->path);
            if (! is_resource($stream)) {
                throw new RuntimeException('The uploaded file could not be found in storage.');
            }
            file_put_contents("{$dir}/upload", $stream);
            (new ScanTiler($scan))->run("{$dir}/upload", $dir);
            $scan->status = MapScan::READY;
            $scan->save();
        } catch (Throwable $e) {
            // Tiles stored before the failure are removed with it.
            Storage::disk('s3')->deleteDirectory($scan->tilePrefix());
            $message = $e instanceof RuntimeException ? $e->getMessage() : null;
            if ($message === null) {
                Log::error('Scan tiling failed', ['scan' => $scan->id, 'exception' => $e]);
            }
            $scan->update(['status' => MapScan::FAILED, 'error' => $message ?? 'Something went wrong while processing the image. The error has been logged.']);
        } finally {
            Process::run(['rm', '-rf', $dir]);
        }
    }
}
