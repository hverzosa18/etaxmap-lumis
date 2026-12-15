<?php

namespace App\Http\Controllers;

use App\Domain\Machinery\MachineryImport;
use App\Models\Machinery;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use RuntimeException;

/**
 * Machinery from a spreadsheet (plan Day 64): POST /machinery/import {file, save}. Without save
 * it only checks the rows; with it, it saves them all, or none when any row is wrong.
 */
class MachineryImportController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        Gate::authorize('import', Machinery::class);
        $request->validate([
            'file' => ['required', 'file', 'max:10240', 'mimes:csv,txt,xlsx,ods'],
            'save' => ['sometimes', 'boolean'],
        ], ['file.mimes' => 'Upload a CSV, Excel (.xlsx) or OpenDocument (.ods) file.', 'file.max' => 'The file is larger than 10 MB.']);
        /** @var UploadedFile $file */
        $file = $request->file('file');
        /** @var User $user */
        $user = $request->user();
        $extension = strtolower($file->getClientOriginalExtension());
        $extension = in_array($extension, ['xlsx', 'ods'], true) ? $extension : 'csv';
        // ogr2ogr tells the format by the file name.
        $path = $file->getRealPath().'.'.$extension;
        copy((string) $file->getRealPath(), $path);

        try {
            $result = (new MachineryImport((int) $user->lgu_id))->run($path, $extension, $user->id, $request->boolean('save'));
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } finally {
            @unlink($path);
        }

        return response()->json(['data' => $result], $result['saved'] > 0 ? 201 : 200);
    }
}
