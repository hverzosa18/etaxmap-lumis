<?php

namespace App\Http\Controllers;

use App\Domain\Imports\ImportReader;
use App\Jobs\ProcessMapScan;
use App\Models\MapScan;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Cadastral scans on the Tax Map (plan Day 48): upload a GeoTIFF (or an image zipped with its
 * world file); a queued job cuts it into tiles; the map loads them through tiles().
 */
class MapScanController extends Controller
{
    public function index(): JsonResponse
    {
        Gate::authorize('viewAny', MapScan::class);

        return response()->json(['data' => MapScan::with('user:id,name')->latest('id')->get()->map(fn ($s) => $this->summary($s))]);
    }

    public function store(Request $request): JsonResponse
    {
        Gate::authorize('create', MapScan::class);
        $data = $request->validate([
            'file' => ['required', 'file', 'max:204800'],
            'name' => ['nullable', 'string', 'max:120'],
            'source_srs' => ['nullable', Rule::in(array_keys(ImportReader::SOURCE_SRS))],
        ]);
        $file = $request->file('file');
        $extension = strtolower($file->getClientOriginalExtension());
        if (! in_array($extension, MapScan::EXTENSIONS, true)) {
            throw ValidationException::withMessages(['file' => 'Upload a GeoTIFF (.tif), or a zip with the image and its world file.']);
        }
        /** @var User $user */
        $user = $request->user();
        $path = $file->storeAs("lgus/{$user->lgu_id}/scans/uploads", Str::uuid().'.'.$extension, 's3');
        $original = $file->getClientOriginalName();
        $scan = MapScan::create([
            'lgu_id' => $user->lgu_id, 'user_id' => $user->id,
            'name' => trim($data['name'] ?? '') ?: Str::limit(pathinfo($original, PATHINFO_FILENAME), 115),
            'original_name' => $original, 'path' => (string) $path, 'source_srs' => $data['source_srs'] ?? null,
        ]);
        ProcessMapScan::dispatch($scan->id, (int) $user->lgu_id);

        return response()->json(['data' => $this->summary($scan->refresh())], 202);
    }

    public function show(MapScan $mapScan): JsonResponse
    {
        Gate::authorize('view', $mapScan);

        return response()->json(['data' => $this->summary($mapScan)]);
    }

    public function update(Request $request, MapScan $mapScan): JsonResponse
    {
        Gate::authorize('update', $mapScan);
        $data = $request->validate(['name' => ['required', 'string', 'max:120']]);
        $mapScan->update(['name' => trim($data['name'])]);

        return response()->json(['data' => $this->summary($mapScan)]);
    }

    public function destroy(MapScan $mapScan): Response
    {
        Gate::authorize('delete', $mapScan);
        abort_if($mapScan->status === MapScan::PROCESSING, 422, 'The scan is still being processed. Try again when it is done.');
        Storage::disk('s3')->deleteDirectory($mapScan->tilePrefix());
        Storage::disk('s3')->delete($mapScan->path);
        $mapScan->delete();

        return response()->noContent();
    }

    /** One map tile, z/x/y as in XYZ tile services. Missing tiles (outside the scan) are 404. */
    public function tile(MapScan $mapScan, int $z, int $x, int $y): Response
    {
        Gate::authorize('view', $mapScan);
        $png = $mapScan->status === MapScan::READY ? Storage::disk('s3')->get("{$mapScan->tilePrefix()}/{$z}/{$x}/{$y}.png") : null;
        abort_if($png === null, 404);

        return response($png, 200, ['Content-Type' => 'image/png', 'Cache-Control' => 'private, max-age=86400']);
    }

    /** @return array<string, mixed> */
    private function summary(MapScan $s): array
    {
        return [
            'id' => $s->id,
            'name' => $s->name,
            'original_name' => $s->original_name,
            'status' => $s->status,
            'error' => $s->error,
            'bounds' => $s->bounds,
            'min_zoom' => $s->min_zoom,
            'max_zoom' => $s->max_zoom,
            'tile_count' => $s->tile_count,
            'uploaded_by' => $s->user?->name,
            'created_at' => $s->created_at?->toIso8601String(),
            'tile_url' => $s->status === MapScan::READY ? "/api/scans/{$s->id}/tiles/{z}/{x}/{y}.png" : null,
        ];
    }
}
