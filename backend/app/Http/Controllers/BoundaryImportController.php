<?php

namespace App\Http\Controllers;

use App\Domain\Gis\BarangayBoundaries;
use App\Domain\Gis\SectionTracer;
use App\Jobs\ProcessBoundaryImport;
use App\Models\Barangay;
use App\Models\BoundaryImport;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use OwenIt\Auditing\Models\Audit;

/**
 * Barangay boundary uploads (plan Day 14): upload a Shapefile (zip) or GeoJSON, a queued job
 * stages its polygons and suggests matches, the System Admin reviews them on a map and saves.
 */
class BoundaryImportController extends Controller
{
    /** Coordinate systems offered when a file has no .prj. */
    public const SOURCE_SRS = ['EPSG:4326', 'EPSG:3123', 'EPSG:3124', 'EPSG:3125', 'EPSG:25393', 'EPSG:25394', 'EPSG:32651', 'EPSG:32650'];

    public function index(): JsonResponse
    {
        Gate::authorize('viewAny', BoundaryImport::class);

        $imports = BoundaryImport::with('user:id,name')->latest()->limit(20)->get();

        return response()->json(['data' => $imports->map(fn ($i) => $this->summary($i))]);
    }

    public function store(Request $request): JsonResponse
    {
        Gate::authorize('create', BoundaryImport::class);
        $data = $request->validate([
            'file' => ['required', 'file', 'max:51200', function ($attribute, $file, $fail) {
                $ext = strtolower($file->getClientOriginalExtension());
                if (! in_array($ext, ['zip', 'geojson', 'json'], true)) {
                    $fail('Upload a zipped Shapefile (.zip) or a GeoJSON file (.geojson).');
                }
            }],
            'source_srs' => ['nullable', Rule::in(self::SOURCE_SRS)],
        ]);

        /** @var User $user */
        $user = $request->user();
        $file = $data['file'];
        $ext = strtolower($file->getClientOriginalExtension());
        $path = $file->storeAs("lgus/{$user->lgu_id}/boundary-imports", Str::uuid().'.'.$ext, 's3');
        abort_if($path === false, 500, 'The file could not be stored.');

        $import = BoundaryImport::create([
            'user_id' => $user->id,
            'original_name' => mb_substr($file->getClientOriginalName(), 0, 255),
            'path' => $path,
            'source_srs' => $data['source_srs'] ?? null,
        ]);
        ProcessBoundaryImport::dispatch($import->id, (int) $user->lgu_id);

        return response()->json(['data' => $this->summary($import->fresh() ?? $import)], 202);
    }

    public function show(BoundaryImport $boundaryImport): JsonResponse
    {
        Gate::authorize('view', $boundaryImport);

        $features = DB::table('boundary_import_features')
            ->where('boundary_import_id', $boundaryImport->id)
            ->orderBy('id')
            ->select('id', 'label', 'properties', 'barangay_id', 'match_method', 'area_sqm')
            ->selectRaw('ST_AsGeoJSON(ST_Multi(ST_SimplifyPreserveTopology(geom, 0.00001)), 6) as geometry')
            ->get()
            ->map(fn ($f) => [
                'id' => $f->id,
                'label' => $f->label,
                'properties' => json_decode($f->properties, true),
                'barangay_id' => $f->barangay_id,
                'match_method' => $f->match_method,
                'area_hectares' => round($f->area_sqm / 10000, 2),
                'geometry' => json_decode($f->geometry, true),
            ]);

        return response()->json(['data' => [...$this->summary($boundaryImport), 'features' => $features]]);
    }

    /** Sets which barangay each feature is (null for none). A barangay can be used once. */
    public function updateMatches(Request $request, BoundaryImport $boundaryImport): JsonResponse
    {
        Gate::authorize('update', $boundaryImport);
        $this->assertStatus($boundaryImport, BoundaryImport::READY);

        $data = $request->validate([
            'matches' => ['required', 'array'],
            'matches.*.feature_id' => ['required', 'integer', Rule::exists('boundary_import_features', 'id')->where('boundary_import_id', $boundaryImport->id)],
            'matches.*.barangay_id' => ['nullable', 'integer', Rule::exists('barangays', 'id')->where('lgu_id', $boundaryImport->lgu_id)],
        ]);

        $chosen = array_filter(array_column($data['matches'], 'barangay_id'));
        $others = $boundaryImport->features()->whereNotIn('id', array_column($data['matches'], 'feature_id'))->whereNotNull('barangay_id')->pluck('barangay_id')->all();
        $all = [...$chosen, ...$others];
        if (count($all) !== count(array_unique($all))) {
            throw ValidationException::withMessages(['matches' => 'Each barangay can be matched to only one shape.']);
        }

        DB::transaction(function () use ($data, $boundaryImport) {
            foreach ($data['matches'] as $m) {
                $feature = $boundaryImport->features()->findOrFail($m['feature_id']);
                if ($feature->barangay_id !== ($m['barangay_id'] ?? null)) {
                    $feature->update(['barangay_id' => $m['barangay_id'] ?? null, 'match_method' => $m['barangay_id'] ? 'manual' : null]);
                }
            }
        });

        return $this->show($boundaryImport);
    }

    /** Copies each matched shape onto its barangay, replacing any earlier boundary. */
    public function save(Request $request, BoundaryImport $boundaryImport): JsonResponse
    {
        Gate::authorize('update', $boundaryImport);
        $this->assertStatus($boundaryImport, BoundaryImport::READY);

        $matched = $boundaryImport->features()->whereNotNull('barangay_id')->get(['id', 'barangay_id']);
        if ($matched->isEmpty()) {
            throw ValidationException::withMessages(['matches' => 'Match at least one shape to a barangay before saving.']);
        }

        DB::transaction(function () use ($matched, $boundaryImport, $request) {
            $had = Barangay::whereIn('id', $matched->pluck('barangay_id'))->whereNotNull('boundary')->pluck('id')->flip();
            // The outlines replaced are kept, so an upload can be looked at and undone.
            BarangayBoundaries::keepVersions($had->keys()->map(fn ($id) => (int) $id)->values()->all(), $request->user(), 'uploaded', $boundaryImport->original_name);
            DB::update(<<<'SQL'
                UPDATE barangays b SET boundary = f.geom, boundary_source = 'uploaded', updated_at = now()
                FROM boundary_import_features f
                WHERE f.boundary_import_id = ? AND f.barangay_id = b.id
                SQL, [$boundaryImport->id]);
            SectionTracer::followBarangays($boundaryImport->lgu_id, $matched->pluck('barangay_id')->map(fn ($id) => (int) $id)->values()->all());

            // Geometry is not a model attribute the auditor sees, so record the change explicitly.
            foreach ($matched as $f) {
                Audit::create([
                    'lgu_id' => $boundaryImport->lgu_id,
                    'user_type' => User::class,
                    'user_id' => $request->user()?->id,
                    'event' => 'boundary_updated',
                    'auditable_type' => Barangay::class,
                    'auditable_id' => $f->barangay_id,
                    'old_values' => ['boundary' => isset($had[$f->barangay_id]) ? 'previous boundary' : null],
                    'new_values' => ['boundary' => "from {$boundaryImport->original_name} (upload #{$boundaryImport->id}, shape #{$f->id})"],
                    'url' => $request->fullUrl(),
                    'ip_address' => $request->ip(),
                    'user_agent' => mb_substr((string) $request->userAgent(), 0, 1023),
                ]);
            }
            $boundaryImport->update(['status' => BoundaryImport::SAVED, 'saved_at' => now()]);
        });

        return response()->json(['data' => [...$this->summary($boundaryImport->fresh() ?? $boundaryImport), 'saved_count' => $matched->count()]]);
    }

    private function assertStatus(BoundaryImport $import, string $status): void
    {
        if ($import->status !== $status) {
            throw ValidationException::withMessages(['status' => "This upload is {$import->status}, so it cannot be changed."]);
        }
    }

    /** @return array<string, mixed> */
    private function summary(BoundaryImport $import): array
    {
        return [
            'id' => $import->id,
            'original_name' => $import->original_name,
            'status' => $import->status,
            'error' => $import->error,
            'source_srs' => $import->source_srs,
            'feature_count' => $import->feature_count,
            'skipped_count' => $import->skipped_count,
            'matched_count' => $import->features()->whereNotNull('barangay_id')->count(),
            'uploaded_by' => $import->user?->name,
            'created_at' => $import->created_at?->toIso8601String(),
            'saved_at' => $import->saved_at?->toIso8601String(),
        ];
    }
}
