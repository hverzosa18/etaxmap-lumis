<?php

namespace App\Http\Controllers;

use App\Domain\Lgus\LguConfig;
use App\Enums\Permission;
use App\Models\Barangay;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * The parcel inventory by barangay (plan Day 75): active parcels per barangay and
 * classification, with how many are mapped and have a PIN, mapped and titled areas, and the
 * buildings and businesses on them. Shown on the Reports page, and as an Excel file.
 */
class InventoryReportController extends Controller
{
    /** GET /reports/inventory */
    public function show(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->report($this->authorizeReport($request))]);
    }

    /** GET /reports/inventory/export: the same as an Excel workbook. */
    public function export(Request $request): BinaryFileResponse
    {
        $user = $this->authorizeReport($request);
        $report = $this->report($user);
        $dir = storage_path('app/tmp/inventory-'.Str::uuid());
        File::ensureDirectoryExists($dir);

        // One row per barangay, then the total; columns in reading order (ogr2ogr keeps the
        // first row's order, and numbers stay numbers).
        $lines = [];
        foreach ([...$report['rows'], ['name' => 'Total', 'psgc_code' => null, ...$report['totals']]] as $row) {
            $properties = ['Barangay' => $row['name'], 'PSGC' => $row['psgc_code']];
            foreach ($report['classes'] as $class) {
                $properties[$class['name']] = $row['by_class'][$class['code']] ?? 0;
            }
            $properties += [
                'Total parcels' => $row['parcels'],
                'Mapped' => $row['mapped'],
                'Mapped %' => $row['parcels'] ? round(100 * $row['mapped'] / $row['parcels'], 1) : null,
                'With PIN' => $row['with_pin'],
                'Without PIN' => $row['parcels'] - $row['with_pin'],
                'Mapped area (ha)' => round($row['mapped_area_sqm'] / 10000, 4),
                'Titled area (ha)' => round($row['titled_area_sqm'] / 10000, 4),
                'Buildings' => $row['buildings'],
                'Businesses' => $row['businesses'],
            ];
            $lines[] = json_encode(['type' => 'Feature', 'geometry' => null, 'properties' => $properties], JSON_UNESCAPED_UNICODE);
        }
        File::put("{$dir}/inventory.geojsonl", implode("\n", $lines)."\n");
        $out = "{$dir}/inventory.xlsx";
        $result = Process::timeout(120)->run(['ogr2ogr', '-f', 'XLSX', $out, "{$dir}/inventory.geojsonl", '-nln', 'Inventory '.now('Asia/Manila')->format('Y-m-d')]);
        if ($result->failed()) {
            File::deleteDirectory($dir);
            throw new RuntimeException('The inventory file could not be written: '.Str::limit(trim($result->errorOutput()), 300));
        }
        $file = "{$dir}.xlsx";
        File::move($out, $file);
        File::deleteDirectory($dir);
        $name = Str::slug(preg_replace('/^(city|municipality) of /i', '', $user->lgu->name ?? 'lgu') ?? 'lgu');

        return response()->download($file, "{$name}-parcel-inventory-".now('Asia/Manila')->format('Ymd').'.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend();
    }

    private function authorizeReport(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->lgu_id !== null && $user->can(Permission::ViewReports->value), 403);

        return $user;
    }

    /**
     * @return array{classes: list<array{code: string, name: string}>, rows: list<array<string, mixed>>, totals: array<string, mixed>, generated_at: string}
     */
    private function report(User $user): array
    {
        /** @var list<array{code: string, name: string}> $configured */
        $configured = LguConfig::resolve($user->lgu?->config)['classifications'];
        $codes = array_column($configured, 'code');
        $classes = [...array_map(fn ($c) => ['code' => $c['code'], 'name' => $c['name']], $configured), ['code' => 'none', 'name' => 'Unclassified']];

        $counts = collect(DB::select(
            'select barangay_id, classification, count(*) as n from parcels where retired_at is null group by barangay_id, classification',
        ))->groupBy('barangay_id');
        $stats = collect(DB::select(
            "select p.barangay_id, count(*) as parcels, count(*) filter (where p.geom is not null) as mapped,
                    count(*) filter (where p.pin is not null) as with_pin,
                    coalesce(sum(ST_Area(p.geom::geography)), 0) as mapped_area_sqm, coalesce(sum(p.titled_area_sqm), 0) as titled_area_sqm,
                    coalesce(sum((select count(*) from buildings b where b.parcel_id = p.id)), 0) as buildings,
                    coalesce(sum((select count(*) from businesses z where z.parcel_id = p.id and z.permit_status <> 'closed')), 0) as businesses
             from parcels p where p.retired_at is null group by p.barangay_id",
        ))->keyBy('barangay_id');

        $empty = ['parcels' => 0, 'mapped' => 0, 'with_pin' => 0, 'mapped_area_sqm' => 0.0, 'titled_area_sqm' => 0.0, 'buildings' => 0, 'businesses' => 0];
        $totals = [...$empty, 'by_class' => array_fill_keys(array_column($classes, 'code'), 0)];
        $rows = [];
        foreach (Barangay::query()->orderBy('name')->get(['id', 'name', 'psgc_code']) as $barangay) {
            $s = $stats->get($barangay->id);
            $row = ['id' => $barangay->id, 'name' => $barangay->name, 'psgc_code' => $barangay->psgc_code, 'by_class' => array_fill_keys(array_column($classes, 'code'), 0)];
            foreach ($empty as $key => $zero) {
                $row[$key] = is_float($zero) ? round((float) ($s->{$key} ?? 0), 2) : (int) ($s->{$key} ?? 0);
                $totals[$key] += $row[$key];
            }
            foreach ($counts->get($barangay->id, collect()) as $c) {
                // Codes no longer in the LGU's list count as unclassified.
                $code = in_array($c->classification, $codes, true) ? $c->classification : 'none';
                $row['by_class'][$code] += (int) $c->n;
                $totals['by_class'][$code] += (int) $c->n;
            }
            $rows[] = $row;
        }
        $totals['mapped_area_sqm'] = round($totals['mapped_area_sqm'], 2);
        $totals['titled_area_sqm'] = round($totals['titled_area_sqm'], 2);

        return ['classes' => $classes, 'rows' => $rows, 'totals' => $totals, 'generated_at' => now()->toIso8601String()];
    }
}
