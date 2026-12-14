<?php

namespace App\Jobs;

use App\Domain\Exports\ParcelExporter;
use App\Jobs\Middleware\ActAsLgu;
use App\Models\Lgu;
use App\Models\ParcelExport;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/** Writes one parcel export and stores it for download (plan Day 46). Runs as the LGU. */
class ProcessParcelExport implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 1800;

    public function __construct(public int $exportId, public int $lguId) {}

    /** @return list<object> */
    public function middleware(): array
    {
        return [new ActAsLgu($this->lguId)];
    }

    public function handle(): void
    {
        $export = ParcelExport::findOrFail($this->exportId);
        $export->update(['status' => ParcelExport::RUNNING, 'error' => null]);
        $dir = sys_get_temp_dir().'/export-'.$export->id.'-'.Str::random(8);
        mkdir($dir);

        try {
            $file = (new ParcelExporter($export))->run($dir);
            $name = ParcelExporter::fileName($export, Lgu::find($export->lgu_id));
            $path = "lgus/{$export->lgu_id}/exports/".Str::uuid().'.'.pathinfo($file, PATHINFO_EXTENSION);
            $stream = fopen($file, 'r');
            if ($stream === false || ! Storage::disk('s3')->writeStream($path, $stream)) {
                throw new RuntimeException('The file could not be saved to storage.');
            }
            $export->update(['status' => ParcelExport::READY, 'file_name' => $name, 'path' => $path, 'size' => filesize($file) ?: 0, 'row_count' => $export->row_count]);
        } catch (Throwable $e) {
            $message = $e instanceof RuntimeException && ! $e instanceof QueryException ? $e->getMessage() : null;
            if ($message === null) {
                Log::error('Parcel export failed', ['export' => $export->id, 'exception' => $e]);
            }
            $export->update(['status' => ParcelExport::FAILED, 'error' => $message ?? 'Something went wrong while writing the file. The error has been logged.']);
        } finally {
            Process::run(['rm', '-rf', $dir]);
        }
    }
}
