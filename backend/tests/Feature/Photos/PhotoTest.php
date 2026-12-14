<?php

use App\Enums\Role;
use App\Models\Barangay;
use App\Models\Building;
use App\Models\Lgu;
use App\Models\Parcel;
use App\Models\Photo;
use App\Models\User;
use Database\Factories\ParcelFactory;
use Database\Seeders\RolesSeeder;
use Database\Seeders\SanJuanCitySeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/* Photos of buildings and parcels (plan Days 59-60). */

beforeEach(function () {
    Storage::fake('s3');
    $this->seed([RolesSeeder::class, SanJuanCitySeeder::class]);
    $this->lgu = Lgu::where('psgc_code', SanJuanCitySeeder::PSGC_CODE)->sole();
    $brgy = Barangay::withoutGlobalScopes()->where('lgu_id', $this->lgu->id)->where('name', 'Greenhills')->sole();
    foreach (['encoder' => Role::Encoder, 'viewer' => Role::Viewer] as $key => $role) {
        $this->{$key} = User::factory()->create(['lgu_id' => $this->lgu->id]);
        $this->{$key}->setLguRole($role);
    }
    $this->parcel = Parcel::factory()->create(['lgu_id' => $this->lgu->id, 'barangay_id' => $brgy->id, 'geom' => ParcelFactory::rectangle(121.05, 14.6)]);
    $this->building = Building::withoutGlobalScopes()->create(['lgu_id' => $this->lgu->id, 'parcel_id' => $this->parcel->id, 'kind' => 'residential']);
});

/** A JPEG of the given size, with EXIF time and GPS position when given. */
function photoFile(int $width = 800, int $height = 600, ?array $gps = null, ?string $taken = null, string $name = 'house.jpg'): UploadedFile
{
    $img = imagecreatetruecolor($width, $height);
    imagefill($img, 0, 0, imagecolorallocate($img, 120, 90, 60));
    ob_start();
    imagejpeg($img, null, 80);
    $jpeg = (string) ob_get_clean();
    if ($gps !== null || $taken !== null) {
        $jpeg = substr($jpeg, 0, 2).exifSegment($gps ?? [14.6, 121.05], $taken ?? '2026:12:01 09:30:00').substr($jpeg, 2);
    }
    $path = tempnam(sys_get_temp_dir(), 'ph').'.jpg';
    file_put_contents($path, $jpeg);

    return new UploadedFile($path, $name, 'image/jpeg', null, true);
}

/** A minimal EXIF APP1 segment: DateTimeOriginal and a GPS position (north-east). */
function exifSegment(array $latLng, string $taken): string
{
    $entry = fn (int $tag, int $type, int $count, string $value) => pack('vvV', $tag, $type, $count).str_pad($value, 4, "\0");
    $dms = function (float $deg) {
        $d = (int) floor($deg);
        $m = (int) floor(($deg - $d) * 60);
        $s = (int) round((($deg - $d) * 60 - $m) * 60 * 1000);

        return pack('VVVVVV', $d, 1, $m, 1, $s, 1000);
    };
    $tiff = "II*\0".pack('V', 8);
    $tiff .= pack('v', 2).$entry(0x8769, 4, 1, pack('V', 38)).$entry(0x8825, 4, 1, pack('V', 76)).pack('V', 0); // IFD0, to 38
    $tiff .= pack('v', 1).$entry(0x9003, 2, 20, pack('V', 56)).pack('V', 0); // Exif IFD, to 56
    $tiff .= str_pad($taken, 20, "\0"); // to 76
    $tiff .= pack('v', 4).$entry(1, 2, 2, 'N').$entry(2, 5, 3, pack('V', 130)).$entry(3, 2, 2, 'E').$entry(4, 5, 3, pack('V', 154)).pack('V', 0); // GPS IFD, to 130
    $tiff .= $dms($latLng[0]).$dms($latLng[1]);
    $body = "Exif\0\0".$tiff;

    return "\xFF\xE1".pack('n', strlen($body) + 2).$body;
}

it('stores a building photo, scales it down, makes a thumbnail and reads its EXIF', function () {
    $photo = $this->actingAs($this->encoder)->post("/api/buildings/{$this->building->id}/photos", [
        'photo' => photoFile(3000, 2000, [14.6012, 121.0503], '2026:12:01 09:30:00'), 'caption' => ' Front view ',
    ], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.caption', 'Front view')->json('data');

    $saved = Photo::findOrFail($photo['id']);
    expect($saved->status)->toBe(Photo::READY)
        ->and([$saved->width, $saved->height])->toBe([2560, 1707])
        ->and($saved->taken_at?->format('Y-m-d H:i'))->toBe('2026-12-01 09:30')
        ->and($saved->path)->toEndWith('.jpg')->not->toContain('.orig.');
    Storage::disk('s3')->assertExists([$saved->path, $saved->thumb_path]);
    expect(Storage::disk('s3')->allFiles())->toHaveCount(2); // the upload itself is not kept
    // The served copy carries no EXIF; the position is kept in the database.
    expect(@exif_read_data('data://image/jpeg;base64,'.base64_encode(Storage::disk('s3')->get($saved->path)))['GPSLatitude'] ?? null)->toBeNull();

    $list = $this->actingAs($this->viewer)->getJson("/api/buildings/{$this->building->id}/photos")->assertOk()->json('data.0');
    expect($list['location']['lat'])->toEqualWithDelta(14.6012, 0.0001)
        ->and($list['location']['lng'])->toEqualWithDelta(121.0503, 0.0001)
        ->and($list['uploaded_by'])->toBe($this->encoder->name);
    $this->actingAs($this->viewer)->get($list['thumb_url'])->assertOk()->assertHeader('Content-Type', 'image/webp');
    $this->actingAs($this->viewer)->get($list['url'])->assertOk();
    $this->actingAs($this->viewer)->getJson('/api/buildings/'.$this->building->id)->assertJsonPath('data.photos', 1);

    $this->actingAs($this->viewer)->getJson('/api/photos/map?bbox=121.04,14.59,121.06,14.61')->assertOk()
        ->assertJsonPath('data.0.id', $saved->id)->assertJsonPath('data.0.parcel_id', $this->parcel->id);
});

it('keeps photos without EXIF, and drops positions outside the Philippines', function () {
    $this->actingAs($this->encoder)->post("/api/parcels/{$this->parcel->id}/photos", ['photo' => photoFile()], ['Accept' => 'application/json'])
        ->assertCreated();
    $this->actingAs($this->encoder)->post("/api/parcels/{$this->parcel->id}/photos", ['photo' => photoFile(gps: [51.5, 0.1])], ['Accept' => 'application/json'])
        ->assertCreated();
    $photos = $this->actingAs($this->viewer)->getJson("/api/parcels/{$this->parcel->id}/photos")->assertOk()->assertJsonCount(2, 'data')->json('data');
    expect(array_column($photos, 'location'))->toBe([null, null])
        ->and(array_column($photos, 'status'))->toBe(['ready', 'ready']);
});

it('refuses files that are not photos, and marks unreadable ones failed', function () {
    $this->actingAs($this->encoder)->post("/api/buildings/{$this->building->id}/photos", ['photo' => UploadedFile::fake()->create('plan.pdf', 100, 'application/pdf')], ['Accept' => 'application/json'])
        ->assertJsonPath('errors.photo.0', 'Upload a JPEG, PNG or WebP photo.');
    $broken = UploadedFile::fake()->createWithContent('broken.jpg', "\xFF\xD8\xFF\xE0 not really a jpeg");
    $this->actingAs($this->encoder)->post("/api/buildings/{$this->building->id}/photos", ['photo' => $broken], ['Accept' => 'application/json']);
    expect(Photo::sole()->status)->toBe(Photo::FAILED);
});

it('lets editors caption and remove photos, and removes them with their building', function () {
    $id = $this->actingAs($this->encoder)->post("/api/buildings/{$this->building->id}/photos", ['photo' => photoFile()], ['Accept' => 'application/json'])->json('data.id');

    $this->actingAs($this->viewer)->patchJson("/api/photos/{$id}", ['caption' => 'x'])->assertForbidden();
    $this->actingAs($this->viewer)->deleteJson("/api/photos/{$id}")->assertForbidden();
    $this->actingAs($this->viewer)->post("/api/buildings/{$this->building->id}/photos", ['photo' => photoFile()], ['Accept' => 'application/json'])->assertForbidden();
    $this->actingAs($this->encoder)->patchJson("/api/photos/{$id}", ['caption' => 'Rear'])->assertOk()->assertJsonPath('data.caption', 'Rear');

    $second = $this->actingAs($this->encoder)->post("/api/buildings/{$this->building->id}/photos", ['photo' => photoFile()], ['Accept' => 'application/json'])->json('data.id');
    $this->actingAs($this->encoder)->deleteJson("/api/photos/{$second}")->assertNoContent();
    expect(Photo::count())->toBe(1)->and(Storage::disk('s3')->allFiles())->toHaveCount(2);

    $this->actingAs($this->encoder)->deleteJson("/api/buildings/{$this->building->id}")->assertNoContent();
    expect(Photo::count())->toBe(0)->and(Storage::disk('s3')->allFiles())->toBe([]);
});

it('keeps retired parcels read-only for photos', function () {
    $this->parcel->forceFill(['retired_at' => now()])->save();
    $this->actingAs($this->encoder)->post("/api/parcels/{$this->parcel->id}/photos", ['photo' => photoFile()], ['Accept' => 'application/json'])->assertForbidden();
});
