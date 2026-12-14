<?php

namespace App\Domain\Parcels;

use App\Domain\Gis\ParcelTiles;
use App\Domain\Lgus\LguConfig;
use App\Models\Barangay;
use App\Models\Lgu;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Builds a fake barangay full of parcels for performance testing (plan Day 20): blocks of
 * 20 × 25 m lots separated by 8 m streets, with owners, PINs in the LGU's format, and a mix of
 * classes and statuses. Some titled areas differ from the mapped area, to exercise warnings.
 * Never for production data.
 */
final class FakeParcelGenerator
{
    public const BARANGAY_NAME = 'Test Barangay (fake data)';

    private const LOTS_PER_ROW = 10;

    private const ROWS_PER_BLOCK = 2;

    private const LOT_W = 20.0;

    private const LOT_H = 25.0;

    private const STREET = 8.0;

    /**
     * @param  array{0: float, 1: float}|null  $origin  south-west corner as lng, lat
     * @return array{barangay: Barangay, parcels: int, owners: int, origin: array{0: float, 1: float}}
     */
    public static function run(Lgu $lgu, int $count, ?array $origin = null): array
    {
        if (app()->isProduction()) {
            throw new RuntimeException('Fake parcels are for development and testing only.');
        }

        return DB::transaction(function () use ($lgu, $count, $origin) {
            self::removeFrom($lgu);
            $config = LguConfig::resolve($lgu->config);
            [$lng0, $lat0] = $origin ?? self::originFor($lgu);

            $barangay = Barangay::withoutGlobalScopes()->create(['lgu_id' => $lgu->id, 'name' => self::BARANGAY_NAME]);

            // Owners: about one for every three parcels, some companies.
            $ownerCount = max(1, intdiv($count, 3));
            $owners = [];
            for ($i = 0; $i < $ownerCount; $i++) {
                $company = random_int(1, 10) === 1;
                $owners[] = [$lgu->id, $company ? 'company' : 'individual', $company ? FakeNames::company() : FakeNames::person(), FakeNames::address()];
            }
            $ownerIds = [];
            foreach (array_chunk($owners, 500) as $chunk) {
                $values = implode(',', array_fill(0, count($chunk), '(?, ?, ?, ?, now(), now())'));
                $ids = DB::select("insert into owners (lgu_id, kind, name, address, created_at, updated_at) values {$values} returning id", array_merge(...$chunk));
                $ownerIds = [...$ownerIds, ...array_map(fn ($r) => (int) $r->id, $ids)];
            }

            $codes = LguConfig::classificationCodes($config);
            $mPerLat = 111320.0;
            $mPerLng = 111320.0 * cos(deg2rad($lat0));
            $blockW = self::LOTS_PER_ROW * self::LOT_W + self::STREET;
            $blockH = self::ROWS_PER_BLOCK * self::LOT_H + self::STREET;
            $blocksAcross = max(1, (int) ceil(sqrt($count / (self::LOTS_PER_ROW * self::ROWS_PER_BLOCK))));

            // Fill each section up to the PIN's parcel field (999 for three digits). Parcels past
            // the last section number stay without a PIN, like drafts.
            $lengths = array_column($config['pin_format']['segments'], 'length', 'key');
            $length = fn (string $key, int $default) => (int) ($lengths[$key] ?? $default);
            $perSection = 10 ** $length('parcel', 3) - 1;
            $lastSection = 10 ** $length('section', 2) - 1;

            $rows = [];
            for ($i = 0; $i < $count; $i++) {
                $block = intdiv($i, self::LOTS_PER_ROW * self::ROWS_PER_BLOCK);
                $inBlock = $i % (self::LOTS_PER_ROW * self::ROWS_PER_BLOCK);
                $x = ($block % $blocksAcross) * $blockW + ($inBlock % self::LOTS_PER_ROW) * self::LOT_W;
                $y = intdiv($block, $blocksAcross) * $blockH + intdiv($inBlock, self::LOTS_PER_ROW) * self::LOT_H;

                // Slightly irregular corners, like real surveyed lots. Each corner moves at most
                // 0.4 m and lots are 1 m apart, so neighbours never overlap.
                $j = fn () => random_int(-40, 40) / 100;
                $corners = [[$x + 0.5 + $j(), $y + 0.5 + $j()], [$x + self::LOT_W - 0.5 + $j(), $y + 0.5 + $j()],
                    [$x + self::LOT_W - 0.5 + $j(), $y + self::LOT_H - 0.5 + $j()], [$x + 0.5 + $j(), $y + self::LOT_H - 0.5 + $j()]];
                $corners[] = $corners[0];
                $wkt = 'MULTIPOLYGON((('.implode(',', array_map(
                    fn ($c) => sprintf('%.8F %.8F', $lng0 + $c[0] / $mPerLng, $lat0 + $c[1] / $mPerLat), $corners)).')))';

                $section = intdiv($i, $perSection) + 1;
                // Most titles agree with the map within 5%; about one in five is off by 10-25%.
                $off = random_int(1, 5) === 1 ? random_int(110, 125) / 100 : random_int(95, 105) / 100;
                $titled = random_int(1, 10) <= 7 ? round((self::LOT_W - 1) * (self::LOT_H - 1) * (random_int(0, 1) ? $off : 2 - $off), 2) : null;
                $rows[] = [
                    $lgu->id, $barangay->id, $section <= $lastSection ? self::pin($config, $section, $i % $perSection + 1) : null, $section,
                    (string) ($i + 1), (string) ($block + 1), $ownerIds[$i % count($ownerIds)],
                    self::weighted(array_combine($codes, array_map(fn ($c) => ['R' => 70, 'C' => 15, 'I' => 3, 'A' => 7, 'S' => 5][$c] ?? 2, $codes))),
                    $wkt, $titled,
                    self::weighted(['assessed' => 55, 'unassessed' => 25, 'for_appraisal' => 12, 'draft' => 8]),
                    self::weighted(['paid' => 60, 'unpaid' => 30, 'delinquent' => 10]),
                ];
            }

            foreach (array_chunk($rows, 500) as $chunk) {
                $values = implode(',', array_fill(0, count($chunk), '(?, ?, ?, ?, ?, ?, ?, ?, ST_GeomFromText(?, 4326), ?, ?, ?, now(), now())'));
                DB::insert('insert into parcels (lgu_id, barangay_id, pin, section, lot_no, block_no, owner_id, classification, geom,
                    titled_area_sqm, assessment_status, tax_status, created_at, updated_at) values '.$values, array_merge(...$chunk));
            }

            // The barangay boundary wraps the generated blocks.
            DB::update('update barangays set boundary = (select ST_Multi(ST_Buffer(ST_ConvexHull(ST_Collect(geom))::geography, 15)::geometry)
                from parcels where barangay_id = ?) where id = ?', [$barangay->id, $barangay->id]);

            ParcelTiles::bump($lgu->id); // inserted with SQL, past the model's events

            return ['barangay' => $barangay, 'parcels' => $count, 'owners' => count($ownerIds), 'origin' => [$lng0, $lat0]];
        });
    }

    /** Removes an earlier fake barangay, its parcels and their owners. */
    public static function removeFrom(Lgu $lgu): void
    {
        $barangayIds = Barangay::withoutGlobalScopes()->where('lgu_id', $lgu->id)->where('name', self::BARANGAY_NAME)->pluck('id');
        if ($barangayIds->isEmpty()) {
            return;
        }
        $ownerIds = DB::table('parcels')->whereIn('barangay_id', $barangayIds)->distinct()->pluck('owner_id')->filter();
        DB::table('parcels')->whereIn('barangay_id', $barangayIds)->delete();
        DB::table('owners')->whereIn('id', $ownerIds)->whereNotExists(fn ($q) => $q->from('parcels')->whereColumn('parcels.owner_id', 'owners.id'))->delete();
        DB::table('barangays')->whereIn('id', $barangayIds)->delete();
        ParcelTiles::bump($lgu->id);
    }

    /**
     * Just east of the LGU's mapped barangays, else a point in San Juan City.
     *
     * @return array{0: float, 1: float}
     */
    private static function originFor(Lgu $lgu): array
    {
        $box = DB::selectOne('select ST_XMax(ST_Extent(boundary)) as x, ST_YMin(ST_Extent(boundary)) as y from barangays where lgu_id = ? and boundary is not null', [$lgu->id]);

        return $box?->x !== null ? [(float) $box->x + 0.003, (float) $box->y] : [121.0500, 14.5950];
    }

    /** @param array<string, mixed> $config */
    private static function pin(array $config, int $section, int $parcel): string
    {
        $values = ['province' => 1, 'municipality' => 1, 'district' => 1, 'barangay' => 999, 'section' => $section, 'parcel' => $parcel];
        $parts = array_map(function (array $s) use ($values) {
            $length = (int) $s['length'];

            return str_pad((string) min($values[$s['key']], 10 ** $length - 1), $length, '0', STR_PAD_LEFT);
        }, $config['pin_format']['segments']);

        return implode($config['pin_format']['separator'], $parts);
    }

    /** @param array<string, int> $weights */
    private static function weighted(array $weights): string
    {
        $roll = random_int(1, array_sum($weights));
        foreach ($weights as $value => $weight) {
            if (($roll -= $weight) <= 0) {
                return (string) $value;
            }
        }

        return (string) array_key_first($weights);
    }
}
