<?php

namespace App\Jobs;

use App\Domain\Imports\ImportCommitter;
use App\Domain\Imports\ImportFields;
use App\Domain\Imports\ImportReader;
use App\Domain\Imports\ImportValidator;
use App\Jobs\Middleware\ActAsLgu;
use App\Models\ParcelImport;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * One step of a data import (plan Day 41), on the queue, as the import's LGU:
 * - read: the uploaded file into the staging table, with a first guess at the column mapping;
 * - validate: check every row against the mapping;
 * - commit: write the checked rows to the parcels, as the person who started the import.
 */
class ProcessParcelImport implements ShouldQueue
{
    use Queueable;

    public const READ = 'read';

    public const VALIDATE = 'validate';

    public const COMMIT = 'commit';

    public int $tries = 1;

    public int $timeout = 3600;

    /** Transactions already open when the job started (a sync queue inside a request or test). */
    private int $outerTransactions = 0;

    public function __construct(public int $importId, public int $lguId, public string $step) {}

    /** @return list<object> */
    public function middleware(): array
    {
        return [new ActAsLgu($this->lguId)];
    }

    public function handle(): void
    {
        $this->outerTransactions = DB::transactionLevel();
        $import = ParcelImport::findOrFail($this->importId);
        match ($this->step) {
            self::READ => $this->read($import),
            self::VALIDATE => $this->validate($import),
            default => $this->commit($import),
        };
    }

    private function read(ParcelImport $import): void
    {
        $import->update(['status' => ParcelImport::READING, 'error' => null]);
        $local = tempnam(sys_get_temp_dir(), 'upl');
        try {
            $stream = Storage::disk('s3')->readStream($import->path);
            if (! is_resource($stream)) {
                throw new RuntimeException('The uploaded file could not be found in storage.');
            }
            file_put_contents($local, $stream);
            ImportReader::read($import, $local);
            $import->refresh();
            $import->update([
                'status' => ParcelImport::MAPPING,
                'mapping' => $import->mapping ?: ImportFields::guess($import->kind, $import->columns),
            ]);
        } catch (Throwable $e) {
            $this->fail($import, $e, ParcelImport::FAILED);
        } finally {
            foreach (glob($local.'*') ?: [] as $file) {
                @unlink($file);
            }
        }
    }

    private function validate(ParcelImport $import): void
    {
        $import->update(['status' => ParcelImport::VALIDATING, 'error' => null, 'progress' => 0, 'progress_total' => $import->row_count]);
        try {
            $counts = (new ImportValidator($import))->run();
            $import->update(['status' => ParcelImport::VALIDATED, 'counts' => $counts, 'validated_at' => now(), 'progress' => $import->row_count]);
        } catch (Throwable $e) {
            $this->fail($import, $e, ParcelImport::MAPPING);
        }
    }

    private function commit(ParcelImport $import): void
    {
        $total = ($import->counts['create'] ?? 0) + ($import->counts['update'] ?? 0);
        $import->update(['status' => ParcelImport::COMMITTING, 'error' => null, 'progress' => 0, 'progress_total' => $total]);
        $user = User::find($import->user_id);
        $before = Auth::user();
        if ($user) {
            Auth::setUser($user); // audits and kept shapes name the person who imported
        }
        // Auditing is off for console processes (seeders, artisan), and Horizon is one: an
        // import must still reach the change history.
        $auditConsole = config('audit.console');
        config(['audit.console' => true]);
        try {
            $result = (new ImportCommitter($import))->run();
            $import->update([
                'status' => ParcelImport::COMMITTED, 'committed_at' => now(), 'progress' => $total,
                'counts' => [...$import->counts, ...$result],
            ]);
        } catch (Throwable $e) {
            // Nothing was saved (one transaction): the import can be checked again and retried.
            $this->fail($import, $e, ParcelImport::VALIDATED);
        } finally {
            Cache::forget(ImportCommitter::progressKey($import->id));
            config(['audit.console' => $auditConsole]);
            if ($before) {
                Auth::setUser($before);
            } elseif ($user) {
                Auth::forgetUser();
            }
        }
    }

    private function fail(ParcelImport $import, Throwable $e, string $status): void
    {
        if ($e instanceof RuntimeException && ! $e instanceof QueryException) {
            $message = $e->getMessage();
        } else {
            Log::error('Parcel import failed', ['import' => $import->id, 'step' => $this->step, 'exception' => $e]);
            $message = $this->step === self::COMMIT
                ? 'The import stopped and nothing was saved. Someone may have changed the same parcels meanwhile: check the file again, then import. The error has been logged.'
                : 'Something went wrong while reading the file. The error has been logged.';
        }
        // A failed step may leave the connection in an aborted transaction.
        while (DB::transactionLevel() > $this->outerTransactions) {
            DB::rollBack();
        }
        $import->update(['status' => $status, 'error' => $message]);
    }
}
