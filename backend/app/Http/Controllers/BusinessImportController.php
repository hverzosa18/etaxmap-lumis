<?php

namespace App\Http\Controllers;

use App\Domain\Businesses\BusinessRecords;
use App\Domain\Imports\Sheet;
use App\Models\Business;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use RuntimeException;

/**
 * A BPLS export (plan Day 68): POST /businesses/import {file, save}. Each row is checked and
 * matched to its parcel by PIN or GPS position; with save, all rows are saved, or none.
 */
class BusinessImportController extends Controller
{
    /** Column names the sheet may use for each field. */
    public const COLUMNS = [
        'bpls_id' => ['bpls id', 'business id', 'account no', 'account number', 'business account no', 'bin'],
        'name' => ['name', 'business name', 'trade name'],
        'owner_name' => ['owner', 'owner name', 'proprietor', 'taxpayer', 'taxpayer name'],
        'tin' => ['tin'],
        'line_of_business' => ['line of business', 'nature of business', 'business line'],
        'kind' => ['kind', 'type', 'category'],
        'address' => ['address', 'business address', 'location'],
        'permit_no' => ['permit no', 'permit number', 'mayor s permit no', 'mayors permit no'],
        'permit_year' => ['permit year', 'year'],
        'permit_status' => ['status', 'permit status'],
        'employees' => ['employees', 'no of employees', 'number of employees'],
        'capital' => ['capital', 'capitalization'],
        'gross_sales' => ['gross sales', 'gross receipts', 'gross'],
        'registered_on' => ['registered on', 'date registered', 'registration date', 'date established'],
        'remarks' => ['remarks', 'notes'],
        'pin' => ['pin', 'property index number'],
        'lat' => ['lat', 'latitude', 'y'],
        'lng' => ['lng', 'lon', 'long', 'longitude', 'x'],
    ];

    public function __invoke(Request $request): JsonResponse
    {
        Gate::authorize('create', Business::class);
        $request->validate([
            'file' => ['required', 'file', 'max:20480', 'mimes:csv,txt,xlsx,ods'],
            'save' => ['sometimes', 'boolean'],
        ], ['file.mimes' => 'Upload a CSV, Excel (.xlsx) or OpenDocument (.ods) file.', 'file.max' => 'The file is larger than 20 MB.']);
        /** @var UploadedFile $file */
        $file = $request->file('file');
        /** @var User $user */
        $user = $request->user();
        $extension = strtolower($file->getClientOriginalExtension());
        $extension = in_array($extension, ['xlsx', 'ods'], true) ? $extension : 'csv';
        $path = $file->getRealPath().'.'.$extension;
        copy((string) $file->getRealPath(), $path);

        try {
            $rows = Sheet::read($path, $extension);
            if ($rows === []) {
                throw new RuntimeException('The file has no rows under its header row.');
            }
            if (count($rows) > BusinessRecords::MAX_BATCH) {
                throw new RuntimeException('The file has '.number_format(count($rows)).' rows. Import at most '.number_format(BusinessRecords::MAX_BATCH).' at a time.');
            }
            [$map, $unknown] = Sheet::columns(array_keys($rows[0]), self::COLUMNS);
            foreach (['bpls_id', 'name'] as $needed) {
                if (! isset($map[$needed])) {
                    throw new RuntimeException('The file has no '.self::COLUMNS[$needed][0].' column. Use the template, or name the columns as it does.');
                }
            }
            $records = [];
            $errors = [];
            foreach ($rows as $i => $raw) {
                $record = [];
                foreach ($map as $field => $column) {
                    $record[$field] = $raw[$column] ?? '';
                }
                if (implode('', $record) === '') {
                    continue;
                }
                $records[$i + 2] = self::values($record, $i + 2, $errors);
            }
            $result = (new BusinessRecords((int) $user->lgu_id))->save($records, $user->id, 'file', $request->boolean('save') && $errors === []);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } finally {
            @unlink($path);
        }
        // Values that could not be read come first, by row.
        $all = [...$errors, ...$result['errors']];
        usort($all, fn ($a, $b) => $a['row'] <=> $b['row']);
        $result['errors'] = array_slice($all, 0, BusinessRecords::MAX_ERRORS);
        $result['more_errors'] += max(0, count($all) - BusinessRecords::MAX_ERRORS);
        $result['saved'] = $result['saved'] && $errors === [];

        return response()->json(['data' => [...$result, 'unknown_columns' => $unknown]], $result['saved'] ? 201 : 200);
    }

    /**
     * Spreadsheet text as record values: labels as codes, numbers without commas, dates as Y-m-d.
     *
     * @param  array<string, string>  $r
     * @param  list<array{row: int, field: string|null, message: string}>  $errors
     * @return array<string, mixed>
     */
    private static function values(array $r, int $row, array &$errors): array
    {
        if (($r['kind'] ?? '') !== '') {
            $r['kind'] = Sheet::choice($r['kind'], Business::KINDS) ?? 'other';
        }
        if (($r['permit_status'] ?? '') !== '') {
            $status = strtolower($r['permit_status']);
            $r['permit_status'] = Sheet::choice($r['permit_status'], Business::STATUSES)
                ?? (in_array($status, ['renewed', 'new', 'approved', 'issued'], true) ? 'active' : (in_array($status, ['retired', 'cancelled', 'canceled'], true) ? 'closed' : $r['permit_status']));
        }
        foreach (['employees', 'capital', 'gross_sales', 'permit_year', 'lat', 'lng'] as $f) {
            if (($r[$f] ?? '') === '') {
                continue;
            }
            $n = Sheet::number($r[$f]);
            if ($n === null) {
                $errors[] = ['row' => $row, 'field' => $f, 'message' => "\"{$r[$f]}\" is not a number."];
            }
            $r[$f] = $n;
        }
        if (($r['registered_on'] ?? '') !== '') {
            $date = Sheet::date($r['registered_on']);
            if ($date === null) {
                $errors[] = ['row' => $row, 'field' => 'registered_on', 'message' => "\"{$r['registered_on']}\" is not a date. Write dates as 2019-05-31 or 05/31/2019."];
            }
            $r['registered_on'] = $date;
        }
        foreach (['employees', 'permit_year'] as $f) {
            if (is_float($r[$f] ?? null)) {
                $r[$f] = (int) round($r[$f]);
            }
        }

        return $r;
    }
}
