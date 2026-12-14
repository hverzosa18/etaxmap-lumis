<?php

namespace App\Http\Controllers;

use App\Enums\Permission;
use App\Jobs\ProcessPhoto;
use App\Models\Building;
use App\Models\Parcel;
use App\Models\Photo;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Photos of buildings and parcels (plan Days 59-60): uploading, the gallery, the files
 * themselves, and photo positions on the map.
 */
class PhotoController extends Controller
{
    /** Largest upload, in kilobytes: phone photos are 2-10 MB. */
    public const MAX_KB = 20 * 1024;

    /** At most this many photos on one parcel or building. */
    public const MAX_PER_OWNER = 50;

    public function buildingIndex(Building $building): JsonResponse
    {
        Gate::authorize('view', $building);

        return $this->list('building', $building->id);
    }

    public function buildingStore(Request $request, Building $building): JsonResponse
    {
        $this->authorizeUpload($request, $building->lgu_id, Permission::EditBuildings, $building->parcel?->isRetired() ?? false);

        return $this->upload($request, 'building', $building->id);
    }

    public function parcelIndex(Parcel $parcel): JsonResponse
    {
        Gate::authorize('view', $parcel);

        return $this->list('parcel', $parcel->id);
    }

    public function parcelStore(Request $request, Parcel $parcel): JsonResponse
    {
        $this->authorizeUpload($request, $parcel->lgu_id, Permission::EditParcelDetails, $parcel->isRetired());

        return $this->upload($request, 'parcel', $parcel->id);
    }

    /** GET /photos/{photo}/file?size=thumb: the photo or its thumbnail. */
    public function file(Request $request, Photo $photo): StreamedResponse
    {
        $this->authorizePhoto($request, $photo, Permission::ViewParcels);
        $thumb = $request->query('size') === 'thumb';
        $path = $photo->status === Photo::READY ? ($thumb ? $photo->thumb_path : $photo->path) : null;
        abort_unless($path && Storage::disk('s3')->exists($path), 404);

        return Storage::disk('s3')->response($path, null, [
            'Content-Type' => $thumb ? 'image/webp' : 'image/jpeg',
            // Files never change under a photo id: a new photo is a new id.
            'Cache-Control' => 'private, max-age=604800, immutable',
        ]);
    }

    /** PATCH /photos/{photo} {caption} */
    public function update(Request $request, Photo $photo): JsonResponse
    {
        $this->authorizePhoto($request, $photo, null);
        $data = $request->validate(['caption' => ['present', 'nullable', 'string', 'max:200']]);
        $photo->update(['caption' => $data['caption'] === null ? null : (trim($data['caption']) ?: null)]);

        return response()->json(['data' => self::present([$photo])[0]]);
    }

    /** DELETE /photos/{photo} */
    public function destroy(Request $request, Photo $photo): JsonResponse
    {
        $this->authorizePhoto($request, $photo, null);
        self::remove([$photo]);

        return response()->json(null, 204);
    }

    /** GET /photos/map?bbox=w,s,e,n: where photos were taken, for photo markers on the map. */
    public function map(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Parcel::class);
        $data = $request->validate(['bbox' => ['required', 'string', 'regex:/^-?\d+(\.\d+)?(,-?\d+(\.\d+)?){3}$/']]);
        [$w, $s, $e, $n] = array_map('floatval', explode(',', $data['bbox']));
        /** @var User $user */
        $user = $request->user();

        $rows = DB::select(
            "select id, photoable_type, photoable_id, caption, taken_at, ST_X(location) as lng, ST_Y(location) as lat,
                    case photoable_type when 'building' then (select parcel_id from buildings where id = photoable_id) else photoable_id end as parcel_id
             from photos
             where lgu_id = ? and status = 'ready' and location is not null
               and ST_Intersects(location, ST_MakeEnvelope(?, ?, ?, ?, 4326))
             order by id desc limit 1000",
            [$user->lgu_id, $w, $s, $e, $n],
        );

        return response()->json(['data' => array_map(fn ($r) => [
            'id' => (int) $r->id,
            'of' => $r->photoable_type,
            'of_id' => (int) $r->photoable_id,
            'parcel_id' => $r->parcel_id === null ? null : (int) $r->parcel_id,
            'caption' => $r->caption,
            'taken_at' => $r->taken_at,
            'lat' => (float) $r->lat,
            'lng' => (float) $r->lng,
            'thumb_url' => "/api/photos/{$r->id}/file?size=thumb",
        ], $rows)]);
    }

    private function list(string $type, int $id): JsonResponse
    {
        $photos = Photo::with('user:id,name')->where('photoable_type', $type)->where('photoable_id', $id)
            ->orderByRaw('coalesce(taken_at, created_at) desc')->orderByDesc('id')->get();

        return response()->json(['data' => self::present($photos->all())]);
    }

    private function upload(Request $request, string $type, int $id): JsonResponse
    {
        $request->validate([
            'photo' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:'.self::MAX_KB],
            'caption' => ['nullable', 'string', 'max:200'],
        ], [
            'photo.mimes' => 'Upload a JPEG, PNG or WebP photo.',
            'photo.max' => 'The photo is larger than 20 MB.',
        ]);
        $count = Photo::where('photoable_type', $type)->where('photoable_id', $id)->count();
        abort_if($count >= self::MAX_PER_OWNER, 422, 'This already has '.self::MAX_PER_OWNER.' photos. Remove some first.');
        /** @var User $user */
        $user = $request->user();
        $file = $request->file('photo');
        abort_unless($file instanceof UploadedFile, 422);

        $extension = strtolower($file->getClientOriginalExtension() ?: $file->extension());
        $path = $file->storeAs("lgus/{$user->lgu_id}/photos/".now()->format('Y/m'), Str::uuid().'.orig.'.$extension, 's3');
        abort_unless(is_string($path), 500, 'The photo could not be stored.');
        $photo = Photo::create([
            'lgu_id' => $user->lgu_id, 'photoable_type' => $type, 'photoable_id' => $id, 'path' => $path,
            'original_name' => Str::limit($file->getClientOriginalName(), 250, ''), 'mime' => (string) $file->getMimeType(),
            'size' => (int) $file->getSize(), 'caption' => trim((string) $request->input('caption')) ?: null,
            'status' => Photo::PROCESSING, 'user_id' => $user->id,
        ]);
        ProcessPhoto::dispatch($photo->id, (int) $user->lgu_id);

        return response()->json(['data' => self::present([$photo->refresh()->load('user:id,name')])[0]], 201);
    }

    private function authorizeUpload(Request $request, int $lguId, Permission $permission, bool $retired): void
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->lgu_id === $lguId && $user->can($permission->value), 403);
        abort_if($retired, 403, 'Retired parcels are read-only.');
    }

    /** Seeing a photo needs the parcel view; changing one, the right to edit what it is of. */
    private function authorizePhoto(Request $request, Photo $photo, ?Permission $permission): void
    {
        /** @var User $user */
        $user = $request->user();
        $permission ??= $photo->photoable_type === 'building' ? Permission::EditBuildings : Permission::EditParcelDetails;
        abort_unless($user->lgu_id === $photo->lgu_id && $user->can($permission->value), 403);
    }

    /**
     * Removes photos and their files.
     *
     * @param  list<Photo>  $photos
     */
    public static function remove(array $photos): void
    {
        foreach ($photos as $photo) {
            Storage::disk('s3')->delete(array_values(array_filter([$photo->path, $photo->thumb_path])));
            $photo->delete();
        }
    }

    /**
     * @param  list<Photo>  $photos
     * @return list<array<string, mixed>>
     */
    public static function present(array $photos): array
    {
        $ids = array_map(fn (Photo $p) => $p->id, $photos);
        $where = $ids === [] ? collect() : collect(DB::select(
            'select id, ST_X(location) as lng, ST_Y(location) as lat from photos where location is not null and id in ('.implode(',', array_fill(0, count($ids), '?')).')',
            $ids,
        ))->keyBy('id');

        return array_map(fn (Photo $p) => [
            'id' => $p->id,
            'of' => $p->photoable_type,
            'of_id' => $p->photoable_id,
            'status' => $p->status,
            'caption' => $p->caption,
            'original_name' => $p->original_name,
            'width' => $p->width,
            'height' => $p->height,
            'size' => $p->size,
            'taken_at' => $p->taken_at?->toIso8601String(),
            'location' => isset($where[$p->id]) ? ['lat' => (float) $where[$p->id]->lat, 'lng' => (float) $where[$p->id]->lng] : null,
            'url' => "/api/photos/{$p->id}/file",
            'thumb_url' => "/api/photos/{$p->id}/file?size=thumb",
            'uploaded_by' => $p->relationLoaded('user') ? $p->user?->name : null,
            'created_at' => $p->created_at?->toIso8601String(),
        ], $photos);
    }
}
