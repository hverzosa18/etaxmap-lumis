<?php

namespace App\Domain\Imports;

use App\Models\Owner;
use App\Models\Parcel;
use App\Models\ParcelImport;
use Clickbar\Magellan\Data\Geometries\MultiPolygon;
use Clickbar\Magellan\Data\Geometries\Polygon;
use Clickbar\Magellan\IO\Parser\Geojson\GeojsonParser;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Writes the rows an import checked (plan Day 41): new parcels, as drafts, and changes to
 * parcels already on the map, through the Parcel model so every change is audited and earlier
 * shapes are kept. All in one transaction: a file is imported whole or not at all. Rows with
 * errors are never written. Progress goes to the cache, as the transaction hides it from others.
 */
final class ImportCommitter
{
    private const CHUNK = 200;

    /** @var array<string, int> lower-case name => owner id */
    private array $owners = [];

    private int $done = 0;

    public function __construct(private readonly ParcelImport $import) {}

    public static function progressKey(int $importId): string
    {
        return "parcel-import:{$importId}:progress";
    }

    /** @return array{created: int, updated: int, owners_created: int} */
    public function run(): array
    {
        $result = ['created' => 0, 'updated' => 0, 'owners_created' => 0];
        Cache::put(self::progressKey($this->import->id), 0, 3600);

        DB::transaction(function () use (&$result) {
            DB::table('parcel_import_rows')
                ->where('parcel_import_id', $this->import->id)->whereIn('action', ['create', 'update'])->where('level', '<>', 'error')
                ->orderBy('id')->select('id', 'row_no', 'action', 'parcel_id', 'values')
                ->selectRaw('ST_AsGeoJSON(geom, 9) as geometry')
                ->chunkById(self::CHUNK, function ($rows) use (&$result) {
                    foreach ($rows as $row) {
                        $values = json_decode($row->values, true);
                        if ($row->action === 'create') {
                            $parcel = $this->create($row, $values, $result);
                            DB::update('update parcel_import_rows set parcel_id = ? where id = ?', [$parcel->id, $row->id]);
                            $result['created']++;
                        } else {
                            $this->update($row, $values, $result);
                            $result['updated']++;
                        }
                        Cache::put(self::progressKey($this->import->id), ++$this->done, 3600);
                    }
                });
        });

        return $result;
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, int>  $result
     */
    private function create(object $row, array $values, array &$result): Parcel
    {
        // source_ref is not fillable (edits must not change it), so it is set explicitly.
        $parcel = new Parcel;
        $parcel->forceFill([
            'lgu_id' => $this->import->lgu_id,
            'barangay_id' => $values['barangay_id'],
            'pin' => $values['pin'] ?? null,
            'section' => $values['section'] ?? null,
            'lot_no' => $values['lot_no'] ?? null,
            'block_no' => $values['block_no'] ?? null,
            'survey_no' => $values['survey_no'] ?? null,
            'title_no' => $values['title_no'] ?? null,
            'owner_id' => isset($values['owner']) ? $this->ownerId($values['owner'], $result) : null,
            'classification' => $values['classification'] ?? null,
            'titled_area_sqm' => $values['titled_area_sqm'] ?? null,
            'assessment_status' => 'draft',
            'remarks' => $values['remarks'] ?? null,
            'source_ref' => $this->import->sourcePrefix().$row->row_no,
            'geom' => self::shape($row->geometry),
        ])->save();

        return $parcel;
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, int>  $result
     */
    private function update(object $row, array $values, array &$result): void
    {
        $parcel = Parcel::whereKey($row->parcel_id)->lockForUpdate()->firstOrFail();
        if ($this->import->kind === ParcelImport::ATTRIBUTES) {
            $changes = array_map(fn ($c) => $c[1], (array) ($values['changes'] ?? []));
        } else {
            // A shape import replaces the shape and fills in the fields the file has.
            $changes = array_intersect_key($values, array_flip(['section', 'lot_no', 'block_no', 'survey_no', 'title_no', 'owner', 'classification', 'titled_area_sqm', 'remarks']));
            $parcel->geom = self::shape($row->geometry);
            if (isset($values['barangay_id'])) {
                $parcel->barangay_id = $values['barangay_id'];
            }
        }
        if (array_key_exists('owner', $changes)) {
            $parcel->owner_id = $changes['owner'] === null ? null : $this->ownerId($changes['owner'], $result);
            unset($changes['owner']);
        }
        $parcel->fill($changes);
        $parcel->save();
    }

    private static function shape(?string $geojson): ?MultiPolygon
    {
        if ($geojson === null) {
            return null;
        }
        $shape = app(GeojsonParser::class)->parse(json_decode($geojson, true));
        if ($shape instanceof Polygon) {
            return MultiPolygon::make([$shape], 4326);
        }

        return $shape instanceof MultiPolygon ? $shape : null;
    }

    /**
     * The owner with this name (ignoring case), created if there is none yet. Similar names are
     * not merged: telling "Juan Cruz" from "Juan dela Cruz" is for a person (Owners screen).
     *
     * @param  array<string, int>  $result
     */
    private function ownerId(string $name, array &$result): int
    {
        $key = mb_strtolower(trim($name));
        if (isset($this->owners[$key])) {
            return $this->owners[$key];
        }
        $owner = Owner::whereRaw('lower(name) = ?', [$key])->orderBy('id')->first();
        if ($owner === null) {
            $owner = Owner::create(['lgu_id' => $this->import->lgu_id, 'name' => trim($name), 'kind' => self::ownerKind($name)]);
            $result['owners_created']++;
        }

        return $this->owners[$key] = $owner->id;
    }

    private static function ownerKind(string $name): string
    {
        if (preg_match('/\b(republic of the philippines|city of|municipality of|province of|government|barangay|dpwh|deped)\b/i', $name)) {
            return 'government';
        }
        if (preg_match('/\b(inc|corp|corporation|company|co|ltd|enterprises?|development|realty|holdings|bank|cooperative)\b\.?/i', $name)) {
            return 'company';
        }

        return 'individual';
    }
}
