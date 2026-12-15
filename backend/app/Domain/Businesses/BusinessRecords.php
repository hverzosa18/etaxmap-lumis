<?php

namespace App\Domain\Businesses;

use App\Domain\Lgus\LguConfig;
use App\Models\Business;
use App\Models\Lgu;
use App\Models\Parcel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Saving business records from the BPLS, from a file (plan Day 68) or its integration (Day 69):
 * each record is checked, matched to its parcel by PIN or by GPS position, and added, or updated
 * when a business with its BPLS ID is already on record. A batch is saved whole or not at all.
 */
final class BusinessRecords
{
    /** Records in one batch, at most. */
    public const MAX_BATCH = 5000;

    /** Errors listed back, at most. */
    public const MAX_ERRORS = 200;

    /** @var array<string, mixed> */
    private array $config;

    public function __construct(private int $lguId)
    {
        $this->config = LguConfig::resolve(Lgu::find($lguId)?->config);
    }

    /**
     * Rules for one record's fields. $bpls: the BPLS ID is required (imports and syncs).
     *
     * @return array<string, mixed>
     */
    public static function rules(bool $bpls, bool $updating = false): array
    {
        $opt = $updating ? 'sometimes' : 'nullable';
        $money = ['numeric', 'min:0', 'max:99999999999999'];

        return [
            'bpls_id' => [$bpls ? 'required' : $opt, 'nullable', 'string', 'max:60'],
            'name' => [$updating ? 'sometimes' : 'required', 'string', 'max:200'],
            'owner_name' => [$opt, 'nullable', 'string', 'max:200'],
            'tin' => [$opt, 'nullable', 'string', 'max:20', 'regex:/^[0-9\- ]+$/'],
            'line_of_business' => [$opt, 'nullable', 'string', 'max:200'],
            'kind' => [$updating ? 'sometimes' : 'nullable', 'string', Rule::in(array_keys(Business::KINDS))],
            'address' => [$opt, 'nullable', 'string', 'max:300'],
            'permit_no' => [$opt, 'nullable', 'string', 'max:60'],
            'permit_year' => [$opt, 'nullable', 'integer', 'min:1950', 'max:'.(now()->year + 1)],
            'permit_status' => [$updating ? 'sometimes' : 'nullable', 'string', Rule::in(array_keys(Business::STATUSES))],
            'employees' => [$opt, 'nullable', 'integer', 'min:0', 'max:1000000'],
            'capital' => [$opt, 'nullable', ...$money],
            'gross_sales' => [$opt, 'nullable', ...$money],
            'registered_on' => [$opt, 'nullable', 'date', 'after_or_equal:1900-01-01', 'before_or_equal:today'],
            'remarks' => [$opt, 'nullable', 'string', 'max:1000'],
            // Where it is: its parcel's PIN, a GPS position, or both.
            'pin' => ['nullable', 'string', 'max:40'],
            'lat' => ['nullable', 'numeric', 'between:4,22', 'required_with:lng'],
            'lng' => ['nullable', 'numeric', 'between:114,127.5', 'required_with:lat'],
        ];
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        return [
            'tin.regex' => 'The TIN has only digits and dashes, e.g. 123-456-789-000.',
            'lat.between' => 'The latitude is not in the Philippines.',
            'lng.between' => 'The longitude is not in the Philippines.',
            'registered_on.before_or_equal' => 'The registration date cannot be in the future.',
        ];
    }

    /**
     * Checks a batch of records, keyed by their row or position, and saves them all when every
     * one is right and $save is set.
     *
     * @param  array<int, array<string, mixed>>  $records
     * @return array{records: int, created: int, updated: int, unchanged: int, saved: bool, on_parcels: int, not_on_parcels: int, errors: list<array{row: int, field: string|null, message: string}>, more_errors: int, unlinked: list<array{row: int, bpls_id: string|null, name: string, address: string|null}>}
     */
    public function save(array $records, int $userId, string $source, bool $save): array
    {
        $errors = [];
        $checked = [];
        $seen = [];
        $pins = $this->parcelsByPin(array_map(fn ($r) => is_string($r['pin'] ?? null) ? $r['pin'] : '', $records));
        foreach ($records as $row => $record) {
            $record = array_map(fn ($v) => is_string($v) ? (trim($v) === '' ? null : trim($v)) : $v, $record);
            $record['kind'] ??= 'other';
            $record['permit_status'] ??= 'active';
            $v = Validator::make($record, self::rules(true), self::messages());
            $rowErrors = [];
            foreach ($v->errors()->messages() as $field => $messages) {
                $rowErrors[] = [$field, $messages[0]];
            }
            $id = is_string($record['bpls_id'] ?? null) ? $record['bpls_id'] : null;
            if ($id !== null && isset($seen[$id])) {
                $rowErrors[] = ['bpls_id', "BPLS ID {$id} is also on row {$seen[$id]}."];
            }
            if ($id !== null) {
                $seen[$id] ??= $row;
            }
            $parcel = null;
            if ($rowErrors === [] && is_string($record['pin'] ?? null)) {
                $parcel = $pins[$this->pin($record['pin'])] ?? null;
                if ($parcel === null) {
                    $rowErrors[] = ['pin', "No active parcel has PIN {$record['pin']}."];
                }
            }
            foreach ($rowErrors as [$field, $message]) {
                $errors[] = ['row' => $row, 'field' => $field, 'message' => $message];
            }
            if ($rowErrors === []) {
                $checked[$row] = [$record, $parcel];
            }
        }

        // Positions matched to parcels in one query.
        $byPoint = $this->parcelsAtPoints(array_filter(array_map(
            fn ($c) => $c[1] === null && isset($c[0]['lat'], $c[0]['lng']) ? [(float) $c[0]['lng'], (float) $c[0]['lat']] : null,
            $checked,
        )));

        $existing = Business::whereIn('bpls_id', array_keys($seen))->get()->keyBy('bpls_id');
        $result = ['records' => count($records), 'created' => 0, 'updated' => 0, 'unchanged' => 0, 'saved' => false, 'on_parcels' => 0, 'not_on_parcels' => 0, 'unlinked' => []];
        $plan = [];
        foreach ($checked as $row => [$record, $parcel]) {
            $old = $existing[$record['bpls_id']] ?? null;
            [$parcelId, $link] = match (true) {
                $parcel !== null => [$parcel->id, 'pin'],
                isset($byPoint[$row]) => [$byPoint[$row], 'location'],
                // No PIN or position this time: a link made by hand, or found before, stays.
                $old !== null && $old->parcel_id !== null => [$old->parcel_id, $old->parcel_link],
                default => [null, null],
            };
            $fields = array_intersect_key($record, array_flip(Business::FIELDS));
            $plan[] = [$old, $fields, $parcelId, $link, $record];
            if ($old === null) {
                $result['created']++;
            } elseif ($this->changes($old, $fields, $parcelId, $record)) {
                $result['updated']++;
            } else {
                $result['unchanged']++;
            }
            if ($parcelId !== null) {
                $result['on_parcels']++;
            } else {
                $result['not_on_parcels']++;
                if (count($result['unlinked']) < 50) {
                    $result['unlinked'][] = ['row' => $row, 'bpls_id' => $record['bpls_id'], 'name' => (string) $record['name'], 'address' => $record['address'] ?? null];
                }
            }
        }

        if ($save && $errors === [] && $plan !== []) {
            DB::transaction(function () use ($plan, $userId, $source) {
                $ids = [];
                foreach ($plan as [$old, $fields, $parcelId, $link, $record]) {
                    $b = $old ?? new Business(['lgu_id' => $this->lguId, 'created_by' => $userId]);
                    // A building stays only while the business is on the same parcel.
                    if ($old !== null && $old->parcel_id !== $parcelId) {
                        $b->building_id = null;
                    }
                    $b->fill([...$fields, 'parcel_id' => $parcelId, 'parcel_link' => $link, 'source' => $old?->source === 'manual' ? 'manual' : $source, 'synced_at' => now()]);
                    if ($b->isDirty() || ! $b->exists) {
                        $b->save();
                    }
                    self::setLocation($b->id, isset($record['lat']) ? (float) $record['lat'] : null, isset($record['lng']) ? (float) $record['lng'] : null, keepIfNull: true);
                    $ids[] = $b->id;
                }
                self::refreshPoints($ids);
            });
            $result['saved'] = true;
        }

        return [...$result, 'errors' => array_slice($errors, 0, self::MAX_ERRORS), 'more_errors' => max(0, count($errors) - self::MAX_ERRORS)];
    }

    /**
     * @param  array<string, mixed>  $fields
     * @param  array<string, mixed>  $record
     */
    private function changes(Business $old, array $fields, ?int $parcelId, array $record): bool
    {
        $copy = (clone $old)->fill($fields);
        $moved = isset($record['lat']) && DB::scalar(
            'select not coalesce(ST_DWithin(location::geography, ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography, 1), false) from businesses where id = ?',
            [(float) $record['lng'], (float) $record['lat'], $old->id],
        );

        return $copy->isDirty() || $old->parcel_id !== $parcelId || (bool) $moved;
    }

    /** Sets or clears a business's own GPS position. */
    public static function setLocation(int $id, ?float $lat, ?float $lng, bool $keepIfNull = false): void
    {
        if ($lat === null || $lng === null) {
            if (! $keepIfNull) {
                DB::update('update businesses set location = null where id = ?', [$id]);
            }

            return;
        }
        DB::update('update businesses set location = ST_SetSRID(ST_MakePoint(?, ?), 4326) where id = ?', [$lng, $lat, $id]);
    }

    /**
     * Where the map shows each business: its own position, else the middle of its building or parcel.
     *
     * @param  list<int>  $ids
     */
    public static function refreshPoints(array $ids): void
    {
        foreach (array_chunk(array_map('intval', $ids), 1000) as $chunk) {
            DB::update('update businesses b set map_point = coalesce(b.location,
                    (select ST_PointOnSurface(g.geom) from buildings g where g.id = b.building_id and g.geom is not null),
                    (select ST_PointOnSurface(p.geom) from parcels p where p.id = b.parcel_id and p.geom is not null and p.retired_at is null))
                where b.id in ('.implode(',', $chunk).')');
        }
    }

    /**
     * After a split or merge: each business goes to the new parcel it stands on (or its building
     * went to), else the first one.
     *
     * @param  list<int>  $parentIds
     * @param  list<int>  $childIds
     */
    public static function follow(array $parentIds, array $childIds): void
    {
        if ($parentIds === [] || $childIds === []) {
            return;
        }
        $parents = implode(',', array_map('intval', $parentIds));
        $children = implode(',', array_map('intval', $childIds));
        $ids = DB::table('businesses')->whereIn('parcel_id', $parentIds)->pluck('id')->all();
        DB::update("update businesses b set parcel_id = coalesce(
                (select g.parcel_id from buildings g where g.id = b.building_id),
                (select c.id from parcels c where c.id in ({$children}) and b.location is not null and ST_Intersects(c.geom, b.location) limit 1),
                ?
            ), updated_at = now(), version = version + 1
            where b.parcel_id in ({$parents})", [(int) $childIds[0]]);
        self::refreshPoints(array_map('intval', $ids));
    }

    /** The PIN in the LGU's own format. */
    private function pin(string $value): string
    {
        $value = trim($value);

        return $value === '' ? '' : (LguConfig::formatPin($value, $this->config) ?? $value);
    }

    /**
     * @param  list<string>  $pins
     * @return array<string, Parcel>
     */
    private function parcelsByPin(array $pins): array
    {
        $pins = array_values(array_unique(array_filter(array_map(fn ($p) => $this->pin($p), $pins))));
        $found = [];
        foreach (array_chunk($pins, 1000) as $chunk) {
            foreach (Parcel::whereIn('pin', $chunk)->whereNull('retired_at')->get(['id', 'pin']) as $p) {
                $found[(string) $p->pin] = $p;
            }
        }

        return $found;
    }

    /**
     * The active parcel each position falls in, by its spatial index (despite row-level security).
     *
     * @param  array<int, array{0: float, 1: float}>  $points  [lng, lat] by row
     * @return array<int, int> parcel id by row
     */
    private function parcelsAtPoints(array $points): array
    {
        $found = [];
        foreach (array_chunk($points, 500, true) as $chunk) {
            $values = [];
            $bindings = [];
            foreach ($chunk as $row => [$lng, $lat]) {
                $values[] = '(?::int, ST_SetSRID(ST_MakePoint(?, ?), 4326))';
                array_push($bindings, $row, $lng, $lat);
            }
            $rows = DB::select('select pt.row, (
                    select p.id from app_parcel_ids_in_box(?, pt.g) as hit(id)
                    join parcels p on p.id = hit.id
                    where p.retired_at is null and ST_Intersects(p.geom, pt.g) order by p.id limit 1
                ) as parcel_id
                from (values '.implode(',', $values).') as pt(row, g)', [$this->lguId, ...$bindings]);
            foreach ($rows as $r) {
                if ($r->parcel_id !== null) {
                    $found[(int) $r->row] = (int) $r->parcel_id;
                }
            }
        }

        return $found;
    }
}
