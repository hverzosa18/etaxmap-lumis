<?php

namespace App\Http\Controllers;

use App\Domain\Parcels\ParcelListQuery;
use App\Jobs\ProcessParcelExport;
use App\Models\Parcel;
use App\Models\ParcelExport;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Parcel exports (plan Day 46): the Parcels page's filtered list as GeoJSON, a zipped Shapefile,
 * KML, CSV or Excel, written by a queued job and downloaded through the app.
 */
class ParcelExportController extends Controller
{
    /** The signed-in user's recent exports. */
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('create', ParcelExport::class);
        $exports = ParcelExport::where('user_id', $request->user()?->id)->latest('id')->limit(10)->get();

        return response()->json([
            'data' => $exports->map(fn ($e) => $this->summary($e)),
            'meta' => ['formats' => collect(ParcelExport::FORMATS)->map(fn ($f, $key) => ['key' => $key, 'label' => $f[0]])->values()],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        Gate::authorize('create', ParcelExport::class);
        $data = $request->validate([
            'format' => ['required', Rule::in(array_keys(ParcelExport::FORMATS))],
            'filters' => ['nullable', 'array'],
        ]);
        /** @var User $user */
        $user = $request->user();
        $withTax = Gate::allows('viewTaxStatus', Parcel::class);
        /** @var array<string, mixed> $given */
        $given = $data['filters'] ?? [];
        $filters = collect($given)
            ->only($withTax ? ParcelListQuery::FILTERS : array_diff(ParcelListQuery::FILTERS, ['tax_status']))
            ->filter(fn ($v) => is_scalar($v) && $v !== '')
            ->map(fn ($v) => is_bool($v) ? ($v ? 'true' : 'false') : mb_substr((string) $v, 0, 200))
            ->all();

        $export = ParcelExport::create([
            'lgu_id' => $user->lgu_id, 'user_id' => $user->id, 'format' => $data['format'], 'filters' => $filters, 'with_tax' => $withTax,
        ]);
        ProcessParcelExport::dispatch($export->id, (int) $user->lgu_id);

        return response()->json(['data' => $this->summary($export->refresh())], 202);
    }

    public function show(ParcelExport $parcelExport): JsonResponse
    {
        Gate::authorize('view', $parcelExport);

        return response()->json(['data' => $this->summary($parcelExport)]);
    }

    public function download(ParcelExport $parcelExport): StreamedResponse
    {
        Gate::authorize('view', $parcelExport);
        abort_unless($parcelExport->status === ParcelExport::READY && $parcelExport->path !== null, 404, 'This export is not ready.');
        abort_unless(Storage::disk('s3')->exists($parcelExport->path), 404, 'This export has been removed. Export again.');

        return Storage::disk('s3')->download($parcelExport->path, $parcelExport->file_name, [
            'Content-Type' => ParcelExport::FORMATS[$parcelExport->format][2],
        ]);
    }

    public function destroy(ParcelExport $parcelExport): Response
    {
        Gate::authorize('delete', $parcelExport);
        if ($parcelExport->path !== null) {
            Storage::disk('s3')->delete($parcelExport->path);
        }
        $parcelExport->delete();

        return response()->noContent();
    }

    /** @return array<string, mixed> */
    private function summary(ParcelExport $e): array
    {
        return [
            'id' => $e->id,
            'format' => $e->format,
            'format_label' => ParcelExport::FORMATS[$e->format][0],
            'filters' => (object) $e->filters,
            'status' => $e->status,
            'error' => $e->error,
            'row_count' => $e->row_count,
            'file_name' => $e->file_name,
            'size' => $e->size,
            'created_at' => $e->created_at?->toIso8601String(),
            'expires_at' => $e->created_at?->addDays(ParcelExport::KEEP_DAYS)->toIso8601String(),
        ];
    }
}
