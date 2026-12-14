<?php

namespace App\Jobs;

use App\Domain\Photos\PhotoProcessor;
use App\Jobs\Middleware\ActAsLgu;
use App\Models\Photo;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/** Makes an uploaded photo's served copy and thumbnail, and reads its EXIF (plan Day 59). Runs as the LGU. */
class ProcessPhoto implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public int $timeout = 120;

    public function __construct(public int $photoId, public int $lguId) {}

    /** @return list<object> */
    public function middleware(): array
    {
        return [new ActAsLgu($this->lguId)];
    }

    public function handle(PhotoProcessor $processor): void
    {
        $photo = Photo::find($this->photoId);
        if (! $photo || $photo->status === Photo::READY) {
            return; // removed while waiting, or done already
        }
        // Phone photos open at up to ~200 MB in GD.
        ini_set('memory_limit', '512M');
        try {
            $processor->run($photo);
        } catch (Throwable $e) {
            if (! $e instanceof RuntimeException) {
                Log::error('Photo processing failed', ['photo' => $photo->id, 'exception' => $e]);
            }
            $photo->forceFill(['status' => Photo::FAILED])->save();
        }
    }
}
