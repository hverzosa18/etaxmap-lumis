<?php

namespace App\Http\Controllers;

use App\Domain\Imports\ImportCommitter;
use App\Domain\Imports\ImportFields;
use App\Domain\Imports\ImportReader;
use App\Jobs\ProcessParcelImport;
use App\Models\ParcelImport;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Data imports (plan Week 8): upload → read on the queue into a staging table → map columns →
 * check every row (validation report) → commit. Nothing reaches the parcels before commit.
 */
class ParcelImportController extends Controller
{
    public function index(): JsonResponse
    {
        Gate::authorize('viewAny', ParcelImport::class);

        $imports = ParcelImport::with('user:id,name')->latest()->limit(30)->get();

        return response()->json([
            'data' => $imports->map(fn ($i) => $this->summary($i)),
            'meta' => ['source_srs' => collect(ImportReader::SOURCE_SRS)->map(fn ($label, $code) => ['code' => $code, 'label' => $label])->values()],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        Gate::authorize('create', ParcelImport::class);
        $data = $request->validate([
            'file' => ['required', 'file', 'max:204800', function ($attribute, $file, $fail) {
                if (ImportReader::format($file->getClientOriginalName()) === null) {
                    $fail('Upload a zipped Shapefile (.zip), GeoJSON, KML, GeoPackage, DXF or DWG drawing, or a CSV, Excel (.xlsx) or OpenDocument (.ods) file.');
                }
            }],
            'source_srs' => ['nullable', Rule::in(array_keys(ImportReader::SOURCE_SRS))],
        ]);

        /** @var User $user */
        $user = $request->user();
        $file = $data['file'];
        $format = (string) ImportReader::format($file->getClientOriginalName());
        $ext = strtolower($file->getClientOriginalExtension());
        $path = $file->storeAs("lgus/{$user->lgu_id}/imports", Str::uuid().'.'.$ext, 's3');
        abort_if($path === false, 500, 'The file could not be stored.');

        $import = ParcelImport::create([
            'user_id' => $user->id,
            'kind' => in_array($format, ImportReader::TABLES, true) ? ParcelImport::ATTRIBUTES : ParcelImport::PARCELS,
            'format' => $format,
            'original_name' => mb_substr($file->getClientOriginalName(), 0, 255),
            'path' => $path,
            'source_srs' => $data['source_srs'] ?? null,
            'options' => ['existing' => 'skip', 'match_by' => 'pin'],
        ]);
        ProcessParcelImport::dispatch($import->id, (int) $user->lgu_id, ProcessParcelImport::READ);

        return response()->json(['data' => $this->summary($import->fresh() ?? $import)], 202);
    }

    public function show(ParcelImport $parcelImport): JsonResponse
    {
        Gate::authorize('view', $parcelImport);

        return response()->json(['data' => $this->detail($parcelImport)]);
    }

    /** Saves the column mapping and options, then checks every row on the queue. */
    public function mapping(Request $request, ParcelImport $parcelImport): JsonResponse
    {
        Gate::authorize('update', $parcelImport);
        $this->assertStatus($parcelImport, [ParcelImport::MAPPING, ParcelImport::VALIDATED]);

        $columns = array_column($parcelImport->columns, 'name');
        $layers = array_column($parcelImport->layers, 'name');
        $data = $request->validate([
            'mapping' => ['present', 'array'],
            'mapping.*' => ['nullable', 'string', Rule::in($columns)],
            'layers' => ['nullable', 'array'],
            'layers.*' => ['string', Rule::in($layers)],
            'existing' => ['nullable', Rule::in(['skip', 'update'])],
            'match_by' => ['nullable', Rule::in(['pin', 'lot_no'])],
        ]);
        $mapping = array_filter(
            array_intersect_key($data['mapping'], array_flip(ImportFields::forKind($parcelImport->kind))),
            fn ($c) => $c !== null && $c !== '',
        );
        $used = array_count_values($mapping);
        if ($used !== [] && max($used) > 1) {
            throw ValidationException::withMessages(['mapping' => 'Each column can be used for one field only.']);
        }
        $matchBy = $data['match_by'] ?? ($parcelImport->options['match_by'] ?? 'pin');
        if ($parcelImport->kind === ParcelImport::ATTRIBUTES && ! isset($mapping[$matchBy])) {
            throw ValidationException::withMessages(['mapping' => $matchBy === 'pin'
                ? 'Choose the column that holds the PIN: it is how each row finds its parcel.'
                : 'Choose the column that holds the lot no.: it is how each row finds its parcel.']);
        }
        if (isset($data['layers']) && $data['layers'] === []) {
            throw ValidationException::withMessages(['layers' => 'Choose at least one layer to import.']);
        }

        $parcelImport->update([
            'mapping' => $mapping,
            'options' => [
                'layers' => $data['layers'] ?? ($parcelImport->options['layers'] ?? null),
                'existing' => $data['existing'] ?? ($parcelImport->options['existing'] ?? 'skip'),
                'match_by' => $matchBy,
            ],
            'status' => ParcelImport::VALIDATING,
            'counts' => [],
            'validated_at' => null,
            'error' => null,
        ]);
        ProcessParcelImport::dispatch($parcelImport->id, $parcelImport->lgu_id, ProcessParcelImport::VALIDATE);

        return response()->json(['data' => $this->detail($parcelImport->fresh() ?? $parcelImport)], 202);
    }

    /** The checked rows, page by page, optionally of one level (error, warning, ok, skipped). */
    public function rows(Request $request, ParcelImport $parcelImport): JsonResponse
    {
        Gate::authorize('view', $parcelImport);
        $request->validate(['level' => ['nullable', Rule::in(['error', 'warning', 'ok', 'skipped', 'problems'])]]);

        $page = DB::table('parcel_import_rows as r')
            ->leftJoin('parcels as p', 'p.id', '=', 'r.parcel_id')
            ->where('r.parcel_import_id', $parcelImport->id)
            ->where('r.level', '<>', 'excluded')
            ->when($request->query('level') === 'problems', fn ($q) => $q->whereIn('r.level', ['error', 'warning']))
            ->when(in_array($request->query('level'), ['error', 'warning', 'ok', 'skipped'], true), fn ($q) => $q->where('r.level', $request->query('level')))
            ->orderBy('r.row_no')
            ->select('r.id', 'r.row_no', 'r.layer', 'r.attributes', 'r.values', 'r.messages', 'r.level', 'r.action', 'r.parcel_id', 'r.area_sqm', 'p.pin as parcel_pin')
            ->cursorPaginate(min(100, max(10, (int) $request->query('per_page', 50))));

        $barangays = DB::table('barangays')->where('lgu_id', $parcelImport->lgu_id)->pluck('name', 'id');

        return response()->json([
            'data' => collect($page->items())->map(function ($r) use ($barangays) {
                $values = json_decode($r->values, true);
                unset($values['pin_section']);
                if (isset($values['barangay_id'])) {
                    $values['barangay'] = $barangays[$values['barangay_id']] ?? null;
                }

                return [
                    'id' => $r->id,
                    'row_no' => $r->row_no,
                    'layer' => $r->layer,
                    'attributes' => json_decode($r->attributes, true),
                    'values' => (object) $values,
                    'messages' => json_decode($r->messages, true),
                    'level' => $r->level,
                    'action' => $r->action,
                    'parcel_id' => $r->parcel_id,
                    'parcel_pin' => $r->parcel_pin,
                    'area_sqm' => $r->area_sqm === null ? null : round((float) $r->area_sqm, 2),
                ];
            }),
            'meta' => ['next_cursor' => $page->nextCursor()?->encode()],
        ]);
    }

    /** The staged shapes as GeoJSON, coloured by level on the review map. */
    public function map(ParcelImport $parcelImport): JsonResponse
    {
        Gate::authorize('view', $parcelImport);

        $json = DB::selectOne(<<<'SQL'
            select json_build_object('type', 'FeatureCollection', 'truncated', count(*) > 5000, 'features', coalesce(json_agg(f) filter (where n <= 5000), '[]')) as fc
            from (
                select row_number() over (order by row_no) as n, json_build_object('type', 'Feature',
                    'geometry', ST_AsGeoJSON(ST_SimplifyPreserveTopology(coalesce(geom, raw), 0.000002), 7)::json,
                    'properties', json_build_object('id', id, 'row_no', row_no, 'level', level, 'action', action)) as f
                from parcel_import_rows
                where parcel_import_id = ? and coalesce(level, '') <> 'excluded' and coalesce(geom, raw) is not null
                  and (geom is not null or GeometryType(raw) <> 'POINT')
            ) s
            SQL, [$parcelImport->id]);

        return response()->json(json_decode($json->fc, true));
    }

    /** The validation report as a CSV file, for checking or fixing the source file. */
    public function report(ParcelImport $parcelImport): StreamedResponse
    {
        Gate::authorize('view', $parcelImport);
        $name = pathinfo($parcelImport->original_name, PATHINFO_FILENAME).' - import check.csv';

        return response()->streamDownload(function () use ($parcelImport) {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            fwrite($out, "\xEF\xBB\xBF"); // so Excel reads it as UTF-8
            fputcsv($out, ['Row', 'Layer', 'Result', 'Action', 'PIN', 'Lot no.', 'Area (m²)', 'Messages']);
            DB::table('parcel_import_rows')->where('parcel_import_id', $parcelImport->id)->where('level', '<>', 'excluded')
                ->orderBy('id')->select('id', 'row_no', 'layer', 'level', 'action', 'values', 'messages', 'area_sqm')
                ->chunkById(1000, function ($rows) use ($out) {
                    foreach ($rows as $r) {
                        $values = json_decode($r->values, true);
                        fputcsv($out, [
                            $r->row_no, $r->layer, $r->level, $r->action, $values['pin'] ?? '', $values['lot_no'] ?? '',
                            $r->area_sqm === null ? '' : round((float) $r->area_sqm, 2),
                            implode(' | ', array_column(json_decode($r->messages, true), 'text')),
                        ]);
                    }
                });
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Writes the checked rows to the parcels, on the queue. */
    public function commit(ParcelImport $parcelImport): JsonResponse
    {
        Gate::authorize('update', $parcelImport);
        $this->assertStatus($parcelImport, [ParcelImport::VALIDATED]);
        if ((($parcelImport->counts['create'] ?? 0) + ($parcelImport->counts['update'] ?? 0)) === 0) {
            throw ValidationException::withMessages(['status' => 'No row can be imported. Fix the errors in the file, or change the column mapping.']);
        }

        $parcelImport->update(['status' => ParcelImport::COMMITTING, 'error' => null]);
        ProcessParcelImport::dispatch($parcelImport->id, $parcelImport->lgu_id, ProcessParcelImport::COMMIT);

        return response()->json(['data' => $this->detail($parcelImport->fresh() ?? $parcelImport)], 202);
    }

    /** Throws away an import that was not committed: its staged rows and the uploaded file. */
    public function destroy(ParcelImport $parcelImport): Response
    {
        Gate::authorize('delete', $parcelImport);
        if ($parcelImport->status === ParcelImport::COMMITTED || $parcelImport->isRunning()) {
            throw ValidationException::withMessages(['status' => $parcelImport->status === ParcelImport::COMMITTED
                ? 'A finished import stays on record. Its parcels can be edited or deleted on the map.'
                : 'Wait for the import to finish this step first.']);
        }
        Storage::disk('s3')->delete($parcelImport->path);
        $parcelImport->delete();

        return response()->noContent();
    }

    /** @param list<string> $allowed */
    private function assertStatus(ParcelImport $import, array $allowed): void
    {
        if (! in_array($import->status, $allowed, true)) {
            throw ValidationException::withMessages(['status' => $import->isRunning()
                ? 'Wait for the import to finish this step first.'
                : "This import is {$import->status}, so this cannot be done now."]);
        }
    }

    /** @return array<string, mixed> */
    private function summary(ParcelImport $import): array
    {
        $progress = $import->progress;
        if ($import->status === ParcelImport::COMMITTING) {
            $progress = (int) Cache::get(ImportCommitter::progressKey($import->id), 0);
        }

        return [
            'id' => $import->id,
            'kind' => $import->kind,
            'format' => $import->format,
            'original_name' => $import->original_name,
            'status' => $import->status,
            'error' => $import->error,
            'progress' => $progress,
            'progress_total' => $import->progress_total,
            'row_count' => $import->row_count,
            'counts' => (object) $import->counts,
            'started_by' => $import->user?->name,
            'created_at' => $import->created_at?->toIso8601String(),
            'validated_at' => $import->validated_at?->toIso8601String(),
            'committed_at' => $import->committed_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function detail(ParcelImport $import): array
    {
        return [
            ...$this->summary($import),
            'source_srs' => $import->source_srs,
            'detected_srs' => $import->detected_srs,
            'layers' => $import->layers,
            'columns' => $import->columns,
            'mapping' => (object) $import->mapping,
            'options' => (object) $import->options,
            'fields' => array_map(fn ($f) => ['key' => $f, 'label' => ImportFields::label($f)], ImportFields::forKind($import->kind)),
            'source_ref_prefix' => $import->sourcePrefix(),
        ];
    }
}
