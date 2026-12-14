<?php

namespace App\Domain\Photos;

use App\Models\Photo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\ImageManager;
use RuntimeException;

/**
 * Turns an uploaded photo into what the app serves (plan Day 59): the photo turned upright and
 * scaled down to at most 2560 px, a 480 px thumbnail, and the time and GPS position the camera
 * recorded. The served files carry no EXIF data; the position is kept in the database.
 */
final class PhotoProcessor
{
    public const MAX_EDGE = 2560;

    public const THUMB_EDGE = 480;

    /** Positions further than this from the Philippines are camera errors, not kept. */
    private const PH = [114.0, 4.0, 127.5, 22.0];

    public function run(Photo $photo): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'photo');
        try {
            $stream = Storage::disk('s3')->readStream($photo->path);
            if (! is_resource($stream)) {
                throw new RuntimeException('The uploaded photo could not be found in storage.');
            }
            file_put_contents($tmp, $stream);
            $exif = self::exif($tmp);

            $manager = new ImageManager(new Driver, autoOrientation: true, strip: true);
            try {
                $image = $manager->read($tmp);
            } catch (\Throwable) {
                throw new RuntimeException('The file is not a photo that can be read.');
            }
            $image->scaleDown(self::MAX_EDGE, self::MAX_EDGE);
            $base = preg_replace('/(\.orig)?\.[^.\/]+$/', '', $photo->path) ?? $photo->path;
            $full = "{$base}.jpg";
            $thumb = "{$base}.thumb.webp";
            Storage::disk('s3')->put($full, (string) $image->toJpeg(85));
            $width = $image->width();
            $height = $image->height();
            Storage::disk('s3')->put($thumb, (string) $image->scaleDown(self::THUMB_EDGE, self::THUMB_EDGE)->toWebp(75));

            if ($full !== $photo->path) {
                Storage::disk('s3')->delete($photo->path);
            }
            $photo->forceFill([
                'path' => $full, 'thumb_path' => $thumb, 'mime' => 'image/jpeg', 'size' => Storage::disk('s3')->size($full),
                'width' => $width, 'height' => $height, 'taken_at' => $exif['taken_at'], 'status' => Photo::READY,
            ])->save();
            if ($exif['lng'] !== null && $exif['lat'] !== null) {
                DB::update('update photos set location = ST_SetSRID(ST_MakePoint(?, ?), 4326) where id = ?', [$exif['lng'], $exif['lat'], $photo->id]);
            }
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * When and where the camera says the photo was taken.
     *
     * @return array{taken_at: Carbon|null, lat: float|null, lng: float|null}
     */
    public static function exif(string $file): array
    {
        $none = ['taken_at' => null, 'lat' => null, 'lng' => null];
        $data = function_exists('exif_read_data') ? @exif_read_data($file) : false;
        if (! is_array($data)) {
            return $none;
        }

        $taken = null;
        foreach (['DateTimeOriginal', 'DateTimeDigitized', 'DateTime'] as $key) {
            if (is_string($data[$key] ?? null) && preg_match('/^\d{4}:\d{2}:\d{2} \d{2}:\d{2}:\d{2}$/', $data[$key])) {
                $taken = Carbon::createFromFormat('Y:m:d H:i:s', $data[$key], config('app.timezone')) ?: null;
                break;
            }
        }
        // A camera with an unset clock says 0000 or the far future.
        if ($taken && ($taken->year < 1990 || $taken->isAfter(now()->addDay()))) {
            $taken = null;
        }

        $lat = self::degrees($data['GPSLatitude'] ?? null, $data['GPSLatitudeRef'] ?? 'N');
        $lng = self::degrees($data['GPSLongitude'] ?? null, $data['GPSLongitudeRef'] ?? 'E');
        [$w, $s, $e, $n] = self::PH;
        if ($lat === null || $lng === null || $lng < $w || $lng > $e || $lat < $s || $lat > $n) {
            [$lat, $lng] = [null, null];
        }

        return ['taken_at' => $taken, 'lat' => $lat, 'lng' => $lng];
    }

    /** EXIF degrees, minutes and seconds ("14/1", "35/1", "1234/100") as decimal degrees. */
    private static function degrees(mixed $parts, mixed $ref): ?float
    {
        if (! is_array($parts) || count($parts) !== 3) {
            return null;
        }
        $values = [];
        foreach ($parts as $part) {
            if (! is_string($part) || ! preg_match('#^(\d+)(?:/(\d+))?$#', $part, $m)) {
                return null;
            }
            $den = isset($m[2]) ? (int) $m[2] : 1;
            if ($den === 0) {
                return null;
            }
            $values[] = (int) $m[1] / $den;
        }
        $deg = $values[0] + $values[1] / 60 + $values[2] / 3600;

        return in_array($ref, ['S', 'W'], true) ? -$deg : $deg;
    }
}
