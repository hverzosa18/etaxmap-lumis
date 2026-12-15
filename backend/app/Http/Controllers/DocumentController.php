<?php

namespace App\Http\Controllers;

use App\Enums\Permission;
use App\Models\Document;
use App\Models\Parcel;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Documents about a parcel (plan Day 71). Everyone who sees parcels sees them; Encoders and up
 * add, describe and remove them. A parcel made by a split or merge also lists the documents of
 * the parcels it came from (its mother lot's title, say), read-only.
 */
class DocumentController extends Controller
{
    private const MAX_KB = 25 * 1024;

    private const MAX_PER_PARCEL = 100;

    private const TYPES = 'pdf,jpg,jpeg,png,tif,tiff,webp,doc,docx,xls,xlsx,odt';

    /** GET /parcels/{parcel}/documents */
    public function index(Request $request, Parcel $parcel): JsonResponse
    {
        $this->authorizeView($request, $parcel->lgu_id);
        // The parcel and every parcel it came from, nearest first.
        $from = DB::select(
            'with recursive up(id, depth) as (
                select ?::bigint, 0
                union select l.parent_id, up.depth + 1 from parcel_lineage l join up on l.child_id = up.id where up.depth < 20
            ) select id, min(depth) as depth from up group by id',
            [$parcel->id],
        );
        $depth = array_column(array_map(fn ($r) => (array) $r, $from), 'depth', 'id');
        $documents = Document::with(['user:id,name', 'parcel:id,pin'])->whereIn('parcel_id', array_keys($depth))->get()
            ->sortBy(fn (Document $d) => [$depth[$d->parcel_id], -($d->issued_on ?? $d->created_at)?->getTimestamp()])
            ->values();

        return response()->json([
            'data' => $documents->map(fn (Document $d) => $this->present($d, $d->parcel_id !== $parcel->id)),
            'meta' => ['kinds' => collect(Document::KINDS)->map(fn ($label, $value) => compact('value', 'label'))->values()],
        ]);
    }

    /** POST /parcels/{parcel}/documents {file, kind, title, reference_no, issued_on, remarks} */
    public function store(Request $request, Parcel $parcel): JsonResponse
    {
        $user = $this->authorizeChange($request, $parcel);
        $data = $request->validate([
            'file' => ['required', 'file', 'mimes:'.self::TYPES, 'max:'.self::MAX_KB],
            ...$this->rules(),
        ], $this->messages());
        abort_if(Document::where('parcel_id', $parcel->id)->count() >= self::MAX_PER_PARCEL, 422, 'This parcel already has '.self::MAX_PER_PARCEL.' documents. Remove some first.');
        $file = $request->file('file');
        abort_unless($file instanceof UploadedFile, 422);

        $extension = strtolower($file->getClientOriginalExtension() ?: (string) $file->extension());
        $path = $file->storeAs("lgus/{$user->lgu_id}/documents/".now()->format('Y/m'), Str::uuid().'.'.$extension, 's3');
        abort_unless(is_string($path), 500, 'The document could not be stored.');
        $document = Document::create([
            ...$this->clean($data),
            'lgu_id' => $user->lgu_id, 'parcel_id' => $parcel->id, 'path' => $path,
            'original_name' => Str::limit($file->getClientOriginalName(), 250, ''), 'mime' => (string) $file->getMimeType(),
            'size' => (int) $file->getSize(), 'user_id' => $user->id,
        ]);

        return response()->json(['data' => $this->present($document->load('user:id,name', 'parcel:id,pin'), false)], 201);
    }

    /** GET /documents/{document}/file: inline for PDFs and pictures, a download for the rest. */
    public function file(Request $request, Document $document): StreamedResponse
    {
        $this->authorizeView($request, $document->lgu_id);
        abort_unless(Storage::disk('s3')->exists($document->path), 404);
        $inline = str_starts_with($document->mime, 'image/') || $document->mime === 'application/pdf';

        return Storage::disk('s3')->response($document->path, $document->original_name, [
            'Content-Type' => $document->mime,
            'Cache-Control' => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ], $inline ? 'inline' : 'attachment');
    }

    /** PATCH /documents/{document} {kind, title, reference_no, issued_on, remarks} */
    public function update(Request $request, Document $document): JsonResponse
    {
        /** @var Parcel $parcel */
        $parcel = $document->parcel;
        $this->authorizeChange($request, $parcel);
        $data = $request->validate(array_map(fn (array $r) => ['sometimes', ...array_diff($r, ['required'])], $this->rules()), $this->messages());
        $document->update($this->clean($data));

        return response()->json(['data' => $this->present($document->refresh()->load('user:id,name', 'parcel:id,pin'), false)]);
    }

    /** DELETE /documents/{document} */
    public function destroy(Request $request, Document $document): JsonResponse
    {
        /** @var Parcel $parcel */
        $parcel = $document->parcel;
        $this->authorizeChange($request, $parcel);
        self::remove([$document]);

        return response()->json(null, 204);
    }

    /**
     * Removes documents and their files.
     *
     * @param  list<Document>  $documents
     */
    public static function remove(array $documents): void
    {
        foreach ($documents as $document) {
            Storage::disk('s3')->delete($document->path);
            $document->delete();
        }
    }

    /** @return array<string, list<mixed>> */
    private function rules(): array
    {
        return [
            'kind' => ['required', Rule::in(array_keys(Document::KINDS))],
            'title' => ['required', 'string', 'max:200'],
            'reference_no' => ['nullable', 'string', 'max:100'],
            'issued_on' => ['nullable', 'date', 'before_or_equal:today', 'after:1900-01-01'],
            'remarks' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /** @return array<string, string> */
    private function messages(): array
    {
        return [
            'file.mimes' => 'Upload a PDF, a picture (JPEG, PNG, TIFF, WebP), or a Word, Excel or OpenDocument file.',
            'file.max' => 'The file is larger than 25 MB.',
            'issued_on.before_or_equal' => 'The date issued cannot be in the future.',
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function clean(array $data): array
    {
        $out = [];
        foreach (['kind', 'title', 'reference_no', 'issued_on', 'remarks'] as $field) {
            if (array_key_exists($field, $data)) {
                $value = is_string($data[$field]) ? trim($data[$field]) : $data[$field];
                $out[$field] = $value === '' ? null : $value;
            }
        }

        return $out;
    }

    private function authorizeView(Request $request, int $lguId): void
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->lgu_id === $lguId && $user->can(Permission::ViewParcels->value), 403);
    }

    private function authorizeChange(Request $request, Parcel $parcel): User
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->lgu_id === $parcel->lgu_id && $user->can(Permission::ManageDocuments->value), 403);
        abort_if($parcel->isRetired(), 403, 'Retired parcels are read-only.');

        return $user;
    }

    /** @return array<string, mixed> */
    private function present(Document $d, bool $inherited): array
    {
        return [
            'id' => $d->id,
            'parcel_id' => $d->parcel_id,
            // A document of a parcel this one was split or merged from.
            'from_pin' => $inherited ? ($d->parcel->pin ?? "parcel #{$d->parcel_id}") : null,
            'kind' => $d->kind,
            'kind_label' => Document::KINDS[$d->kind] ?? $d->kind,
            'title' => $d->title,
            'reference_no' => $d->reference_no,
            'issued_on' => $d->issued_on?->toDateString(),
            'remarks' => $d->remarks,
            'original_name' => $d->original_name,
            'mime' => $d->mime,
            'size' => $d->size,
            'url' => "/api/documents/{$d->id}/file",
            'added_by' => $d->user?->name,
            'created_at' => $d->created_at?->toIso8601String(),
        ];
    }
}
