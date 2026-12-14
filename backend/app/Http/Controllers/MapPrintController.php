<?php

namespace App\Http\Controllers;

use App\Domain\Print\Gotenberg;
use App\Domain\Print\MapSheet;
use App\Models\Barangay;
use App\Models\Lgu;
use App\Models\Parcel;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Print the tax map (plan Day 51): the view on screen as a PDF map sheet with a title block,
 * north arrow, scale bar and legend, at a standard scale. Rendered from a Blade page by
 * Gotenberg; the PDF is returned directly (a sheet takes a few seconds).
 */
class MapPrintController extends Controller
{
    public function __invoke(Request $request): Response
    {
        Gate::authorize('viewAny', Parcel::class);
        $data = $request->validate([
            'bbox' => ['required', 'array', 'size:4'],
            'bbox.*' => ['required', 'numeric'],
            'paper' => ['required', Rule::in(array_keys(MapSheet::PAPERS))],
            'orientation' => ['required', Rule::in(['portrait', 'landscape'])],
            'scale' => ['nullable', 'integer', Rule::in(MapSheet::SCALES)],
            'color_by' => ['required', Rule::in(['cls', 'assess', 'tax'])],
            'barangay_id' => ['nullable', 'integer'],
            'labels' => ['boolean'],
            'title' => ['nullable', 'string', 'max:120'],
        ]);
        $withTax = Gate::allows('viewTaxStatus', Parcel::class);
        if ($data['color_by'] === 'tax' && ! $withTax) {
            throw ValidationException::withMessages(['color_by' => 'Only Assessors and the Treasurer can print tax status.']);
        }
        $bbox = array_map('floatval', array_values($data['bbox']));
        [$minLng, $minLat, $maxLng, $maxLat] = $bbox;
        if ($minLng < -180 || $maxLng > 180 || $minLat < -90 || $maxLat > 90 || $minLng >= $maxLng || $minLat >= $maxLat) {
            throw ValidationException::withMessages(['bbox' => 'The map view is not valid.']);
        }

        /** @var User $user */
        $user = $request->user();
        /** @var Lgu $lgu */
        $lgu = Lgu::findOrFail($user->lgu_id);
        $barangay = isset($data['barangay_id']) ? Barangay::findOrFail($data['barangay_id']) : null;

        $sheet = new MapSheet($lgu, $bbox, [
            'paper' => $data['paper'],
            'orientation' => $data['orientation'],
            'scale' => isset($data['scale']) ? (int) $data['scale'] : null,
            'color_by' => $data['color_by'],
            'barangay_id' => $barangay?->id,
            'labels' => (bool) ($data['labels'] ?? true),
            'with_tax' => $withTax,
        ]);
        try {
            $s = $sheet->build();
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['bbox' => $e->getMessage()]);
        }

        $title = trim((string) ($data['title'] ?? '')) ?: ($barangay ? "Tax Map · Barangay {$barangay->name}" : 'Tax Map');
        $html = view('print.map-sheet', [
            's' => $s,
            'lgu' => $lgu,
            'title' => $title,
            'subtitle' => $barangay ? "Barangay {$barangay->name} only" : null,
            'printedBy' => $user->name,
            'printedAt' => now('Asia/Manila'),
            'logo' => $this->logo($lgu),
        ])->render();

        [$w, $h] = $sheet->page();
        try {
            $pdf = Gotenberg::htmlToPdf($html, $w, $h);
        } catch (RuntimeException $e) {
            abort(503, $e->getMessage());
        }
        $name = Str::slug($lgu->name).'-tax-map-1-'.$s['scale'].'-'.now('Asia/Manila')->format('Ymd-Hi').'.pdf';

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** The LGU's logo as a data URI, since Gotenberg cannot reach the object store. */
    private function logo(Lgu $lgu): ?string
    {
        if (! $lgu->logo_path) {
            return null;
        }
        try {
            $bytes = Storage::disk('s3')->get($lgu->logo_path);
        } catch (Throwable) {
            return null;
        }
        if (! $bytes) {
            return null;
        }
        $type = str_ends_with(strtolower($lgu->logo_path), '.png') ? 'image/png' : 'image/jpeg';

        return "data:{$type};base64,".base64_encode($bytes);
    }
}
