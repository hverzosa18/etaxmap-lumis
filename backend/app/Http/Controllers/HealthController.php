<?php

namespace App\Http\Controllers;

use App\Domain\Gis\PostGis;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use Throwable;

class HealthController extends Controller
{
    /**
     * Health of the API and the services it depends on.
     *
     * Returns 200 when every check passes, 503 otherwise.
     */
    public function __invoke(PostGis $postgis): JsonResponse
    {
        $checks = [
            'database' => $this->check(fn () => 'PostGIS '.$postgis->version()),
            'redis' => $this->check(fn () => Redis::connection()->ping() ? 'ok' : 'no reply'),
            'storage' => $this->check(fn () => $this->storageStatus()),
        ];

        $healthy = collect($checks)->every(fn (array $c) => $c['ok']);

        return response()->json([
            'status' => $healthy ? 'ok' : 'degraded',
            'app' => config('app.name'),
            'environment' => app()->environment(),
            'checks' => $checks,
        ], $healthy ? 200 : 503);
    }

    private function storageStatus(): string
    {
        $disk = Storage::disk('s3');

        // Real S3 / SeaweedFS: ask for the bucket itself (throws if missing or unreachable).
        if (method_exists($disk, 'getClient')) {
            $disk->getClient()->headBucket(['Bucket' => config('filesystems.disks.s3.bucket')]);

            return 'bucket '.config('filesystems.disks.s3.bucket');
        }

        $disk->files();

        return 'ok';
    }

    /** @return array{ok: bool, detail: string} */
    private function check(callable $probe): array
    {
        try {
            return ['ok' => true, 'detail' => (string) $probe()];
        } catch (Throwable $e) {
            return ['ok' => false, 'detail' => class_basename($e).': '.$e->getMessage()];
        }
    }
}
