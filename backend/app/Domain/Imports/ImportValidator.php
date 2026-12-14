<?php

namespace App\Domain\Imports;

use App\Domain\Barangays\PsgcBarangayFile;
use App\Domain\Lgus\LguConfig;
use App\Domain\Parcels\LegacyGisImport;
use App\Domain\Pins\PinGenerator;
use App\Models\Barangay;
use App\Models\Lgu;
use App\Models\ParcelImport;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Checks every staged row of an import before anything is saved (plan Days 41-44) and writes
 * the result back to the row: the parcel fields (values), what would happen (action: create,
 * update or skip), and messages with a level (error, warning, info). Rows with errors are never saved.
 *
 * Shapes (parcels imports): polygons, and closed CAD lines turned into polygons (ST_BuildArea);
 * invalid ones repaired; outside the Philippines (wrong coordinate system); outside every
 * barangay; already on the map; overlapping existing parcels or each other; mapped vs titled area.
 * PINs: padded to the format, one row per PIN, never a retired PIN, codes matching the barangay;
 * a PIN already on the map is skipped, or updates that parcel when the user chose so.
 * Attributes (spreadsheet imports): each row must find exactly one parcel by PIN or lot no.; only
 * the fields that change are written, and empty cells change nothing.
 */
final class ImportValidator
{
    private const CHUNK = 500;

    /** Philippines in longitude/latitude, with a margin. */
    private const PH = [114.0, 4.0, 127.5, 22.0];

    /** Share of both shapes' area from which a new shape is taken to be a parcel already on the map. */
    private const SAME_SHAPE = 0.9;

    /** @var array<string, mixed> */
    private array $config;

    /** @var Collection<int, Barangay> */
    private Collection $barangays;

    /** @var array<string, int> normalised name or code => barangay id */
    private array $barangayKeys = [];

    public function __construct(private readonly ParcelImport $import)
    {
        $lgu = Lgu::findOrFail($import->lgu_id);
        $this->config = LguConfig::resolve($lgu->config);
        $this->barangays = Barangay::withoutGlobalScopes()->where('lgu_id', $import->lgu_id)->get()->keyBy('id');
        foreach ($this->barangays as $b) {
            foreach (self::barangayKeys($b->name) as $key) {
                $this->barangayKeys[$key] ??= $b->id;
            }
            foreach ([$b->psgc_code, $b->correspondence_code] as $code) {
                if ($code) {
                    $this->barangayKeys[$code] = $b->id;
                }
            }
        }
    }

    /** @return array<string, int> counts by level and action */
    public function run(): array
    {
        $this->reset();
        if ($this->import->kind === ParcelImport::PARCELS) {
            $this->buildShapes();
        }
        $this->mapValues();
        if ($this->import->kind === ParcelImport::PARCELS) {
            $this->checkShapes();
            $this->checkPins();
            $this->checkOverlaps();
        } else {
            $this->matchParcels();
        }

        return $this->finish();
    }

    /** Clears an earlier check; rows of CAD layers or sheets not chosen are left out. */
    private function reset(): void
    {
        DB::update("update parcel_import_rows set values = '{}', messages = '[]', level = null, action = null, parcel_id = null, geom = null, area_sqm = null where parcel_import_id = ?", [$this->import->id]);
        $layers = $this->import->options['layers'] ?? null;
        if (is_array($layers) && $layers !== []) {
            DB::table('parcel_import_rows')->where('parcel_import_id', $this->import->id)
                ->where(fn ($q) => $q->whereNotIn('layer', $layers)->orWhereNull('layer'))
                ->update(['level' => 'excluded', 'action' => 'skip']);
        }
    }

    /** Polygons as they are; closed lines (CAD polylines) as the area they enclose. Anything else is skipped. */
    private function buildShapes(): void
    {
        DB::update(<<<'SQL'
            update parcel_import_rows r set geom = s.g, area_sqm = ST_Area(s.g::geography),
                messages = case when s.repaired then r.messages || jsonb_build_array(jsonb_build_object('level', 'warning',
                    'text', 'The shape was invalid (for example, crossing edges) and has been repaired. Check it on the map.')) else r.messages end
            from (
                select id, ST_Multi(ST_CollectionExtract(ST_MakeValid(case when GeometryType(raw) = 'LINESTRING' then ST_BuildArea(raw) else raw end), 3)) as g,
                       GeometryType(raw) <> 'LINESTRING' and not ST_IsValid(raw) as repaired
                from parcel_import_rows
                where parcel_import_id = ? and level is null
                  and (GeometryType(raw) in ('POLYGON', 'MULTIPOLYGON') or (GeometryType(raw) = 'LINESTRING' and ST_IsClosed(raw) and ST_NPoints(raw) >= 4))
            ) s
            where s.id = r.id and s.g is not null and not ST_IsEmpty(s.g)
            SQL, [$this->import->id]);

        // CAD drawings hold text, road lines and the like: skipped quietly. In other files a row
        // without a polygon is a problem to fix.
        $cad = in_array($this->import->format, ['dxf', 'dwg'], true);
        DB::update(<<<'SQL'
            update parcel_import_rows set action = 'skip', level = case when ? then 'skipped' else 'error' end,
                messages = messages || jsonb_build_array(jsonb_build_object('level', case when ? then 'info' else 'error' end, 'text',
                    case when raw is null then 'This row has no shape.'
                         else 'Not a closed shape (' || initcap(GeometryType(raw)) || '), so not a parcel.' end))
            where parcel_import_id = ? and level is null and geom is null
            SQL, [$cad, $cad, $this->import->id]);
    }

    /** Reads each row's mapped columns into parcel fields. */
    private function mapValues(): void
    {
        $mapping = $this->import->mapping;
        $pinGenerator = new PinGenerator($this->config);
        $lengths = array_map(fn (array $s) => (int) $s['length'], $this->config['pin_format']['segments']);
        $separator = (string) $this->config['pin_format']['separator'];
        $example = LguConfig::pinExample($this->config);
        /** @var list<array{code: string, name: string}> $classList */
        $classList = $this->config['classifications'];
        $classes = collect($classList);
        $attributesOnly = $this->import->kind === ParcelImport::ATTRIBUTES;

        $this->eachRow(function (object $row) use ($mapping, $lengths, $separator, $example, $classes, $pinGenerator, $attributesOnly) {
            /** @var array<string, mixed> $attributes */
            $attributes = json_decode($row->attributes, true);
            $cell = function (string $field) use ($mapping, $attributes): ?string {
                $column = $mapping[$field] ?? null;
                $value = $column === null ? null : ($attributes[$column] ?? null);

                return $value === null || trim((string) $value) === '' ? null : trim((string) $value);
            };
            $values = [];
            $messages = [];

            if (($pin = $cell('pin')) !== null) {
                $formatted = LguConfig::formatPin($pin, $this->config) ?? LegacyGisImport::padPin($pin, $lengths, $separator);
                if ($formatted === null) {
                    $messages[] = $attributesOnly
                        ? ['level' => 'error', 'text' => "The PIN \"{$pin}\" does not fit your PIN format (for example {$example})."]
                        : ['level' => 'warning', 'text' => "The PIN \"{$pin}\" does not fit your PIN format (for example {$example}), so it is left out."];
                } else {
                    $values['pin'] = $formatted;
                    $values['pin_section'] = LguConfig::sectionFromPin($formatted, $this->config);
                }
            }
            if (($name = $cell('barangay')) !== null) {
                $id = $this->barangayId($name);
                if ($id === null) {
                    $messages[] = ['level' => 'error', 'text' => "\"{$name}\" is not one of your barangays."];
                } else {
                    $values['barangay_id'] = $id;
                }
            }
            if (($section = $cell('section')) !== null) {
                if (ctype_digit($section) && (int) $section > 0 && (int) $section < 10000) {
                    $values['section'] = (int) $section;
                } else {
                    $messages[] = ['level' => 'warning', 'text' => "The section \"{$section}\" is not a number, so it is left out."];
                }
            }
            foreach (['lot_no' => 50, 'block_no' => 50, 'survey_no' => 100, 'title_no' => 100, 'owner' => 255, 'remarks' => 2000] as $field => $max) {
                if (($text = $cell($field)) !== null) {
                    $values[$field] = mb_substr($text, 0, $max);
                }
            }
            if (($class = $cell('classification')) !== null) {
                $hit = $classes->first(fn ($c) => strcasecmp($c['code'], $class) === 0 || strcasecmp($c['name'], $class) === 0);
                if ($hit) {
                    $values['classification'] = $hit['code'];
                } else {
                    $messages[] = ['level' => 'warning', 'text' => "The class \"{$class}\" is not one of your classification codes, so it is left empty."];
                }
            }
            if (($area = $cell('titled_area')) !== null) {
                $number = preg_replace('/,|\s|sq\.?\s*m\.?|m2|m²|sqm/i', '', $area) ?? '';
                if (is_numeric($number) && (float) $number > 0) {
                    $values['titled_area_sqm'] = round((float) $number, 2);
                } else {
                    $messages[] = ['level' => 'warning', 'text' => "The titled area \"{$area}\" is not a number, so it is left out."];
                }
            }
            // The PIN's barangay codes must be the barangay's (checked again once shapes give the barangay).
            if (! $attributesOnly && isset($values['pin'], $values['barangay_id'])
                && ($problem = $pinGenerator->mismatch($this->barangays[$values['barangay_id']], $values['pin'])) !== null) {
                $messages[] = ['level' => 'warning', 'text' => $problem.' The PIN is left out.'];
                unset($values['pin'], $values['pin_section']);
            }

            return [$values, $messages];
        });
    }

    /** Outside the Philippines, too small, outside every barangay; barangay and section from the shape's location. */
    private function checkShapes(): void
    {
        $id = $this->import->id;
        [$w, $s, $e, $n] = self::PH;
        $this->flag('ST_XMin(geom) < ? or ST_YMin(geom) < ? or ST_XMax(geom) > ? or ST_YMax(geom) > ?', [$w, $s, $e, $n],
            'error', "'The shape lies outside the Philippines: the file''s coordinate system is probably wrong.'");
        $this->flag('area_sqm < 1', [], 'error', "'The shape is smaller than 1 m².'");

        // Barangay from the outline the shape lies in, when the file has no barangay column.
        DB::update(<<<'SQL'
            update parcel_import_rows r set values = r.values || jsonb_build_object('barangay_id', b.id)
            from barangays b
            where r.parcel_import_id = ? and r.level is null and r.geom is not null and not (r.values ?? 'barangay_id')
              and b.lgu_id = r.lgu_id and b.boundary is not null and ST_Intersects(b.boundary, ST_PointOnSurface(r.geom))
            SQL, [$id]);
        $this->flag("not (values ?? 'barangay_id')", [], 'error',
            "'The shape lies outside every barangay outline. Add a barangay column, or upload the barangay boundaries first.'");

        // Section from the PIN, else from the section outline the shape lies in.
        DB::update(<<<'SQL'
            update parcel_import_rows set values = values || jsonb_build_object('section', (values->>'pin_section')::int)
            where parcel_import_id = ? and not (values ?? 'section') and coalesce(values->>'pin_section', '') <> ''
            SQL, [$id]);
        DB::update(<<<'SQL'
            update parcel_import_rows r set values = r.values || jsonb_build_object('section', s.number)
            from sections s
            where r.parcel_import_id = ? and r.level is null and r.geom is not null and not (r.values ?? 'section')
              and s.lgu_id = r.lgu_id and s.barangay_id = (r.values->>'barangay_id')::bigint and s.boundary is not null
              and ST_Intersects(s.boundary, ST_PointOnSurface(r.geom))
            SQL, [$id]);

        // Mapped vs titled area.
        $tolerance = (float) ($this->config['mapping']['area_tolerance_percent'] ?? 10);
        $this->flag(
            "(values->>'titled_area_sqm')::numeric > 0 and abs(area_sqm - (values->>'titled_area_sqm')::numeric) / (values->>'titled_area_sqm')::numeric * 100 > ?",
            [$tolerance], 'warning',
            "format('The mapped area (%s m²) differs from the titled area (%s m²) by more than %s%%.', round(area_sqm::numeric, 2), values->>'titled_area_sqm', ?::text)",
            [(string) $tolerance],
        );
    }

    /** One row per PIN; PINs already on the map; retired PINs; codes against the barangay. */
    private function checkPins(): void
    {
        $id = $this->import->id;
        DB::update(<<<'SQL'
            update parcel_import_rows r set values = r.values - 'pin',
                messages = r.messages || jsonb_build_array(jsonb_build_object('level', 'warning',
                    'text', format('Row %s of this file has the same PIN (%s) and keeps it. This parcel is imported without a PIN.', d.first_row, r.values->>'pin')))
            from (select id, first_value(row_no) over (partition by values->>'pin' order by row_no) as first_row,
                         row_number() over (partition by values->>'pin' order by row_no) as n
                  from parcel_import_rows where parcel_import_id = ? and level is null and values ?? 'pin') d
            where d.id = r.id and d.n > 1
            SQL, [$id]);

        DB::update(<<<'SQL'
            update parcel_import_rows r set values = r.values - 'pin',
                messages = r.messages || jsonb_build_array(jsonb_build_object('level', 'warning',
                    'text', format('The PIN %s belonged to a parcel replaced by a split or merge. PINs are never given out again, so it is left out.', p.pin)))
            from parcels p
            where r.parcel_import_id = ? and r.level is null and r.values ?? 'pin'
              and p.lgu_id = r.lgu_id and p.pin = r.values->>'pin' and p.retired_at is not null
            SQL, [$id]);

        $update = ($this->import->options['existing'] ?? 'skip') === 'update';
        DB::update(<<<'SQL'
            update parcel_import_rows r set parcel_id = p.id,
                action = case when ? then 'update' else 'skip' end,
                level = case when ? then r.level else 'skipped' end,
                messages = r.messages || jsonb_build_array(jsonb_build_object('level', 'info', 'text',
                    case when ? then format('PIN %s is already on the map: its shape and details will be updated.', p.pin)
                         else format('PIN %s is already on the map, so this row is skipped.', p.pin) end))
            from parcels p
            where r.parcel_import_id = ? and r.level is null and r.values ?? 'pin'
              and p.lgu_id = r.lgu_id and p.pin = r.values->>'pin' and p.retired_at is null
            SQL, [$update, $update, $update, $id]);

        // Barangay codes in the PIN, now that every shape has its barangay.
        $generator = new PinGenerator($this->config);
        DB::table('parcel_import_rows')->where('parcel_import_id', $id)->whereNull('level')->whereRaw("values ?? 'pin' and values ?? 'barangay_id'")
            ->orderBy('id')->select('id', 'values', 'messages')->chunkById(self::CHUNK, function ($rows) use ($generator) {
                foreach ($rows as $row) {
                    $values = json_decode($row->values, true);
                    $barangay = $this->barangays[$values['barangay_id']] ?? null;
                    $problem = $barangay ? $generator->mismatch($barangay, $values['pin']) : null;
                    if ($problem !== null) {
                        $messages = json_decode($row->messages, true);
                        $messages[] = ['level' => 'warning', 'text' => $problem.' The PIN is left out.'];
                        unset($values['pin']);
                        DB::update('update parcel_import_rows set values = ?::jsonb, messages = ?::jsonb where id = ?', [json_encode((object) $values), json_encode($messages), $row->id]);
                    }
                }
            });
    }

    /** Shapes already on the map, and overlaps with parcels on the map and with other rows. */
    private function checkOverlaps(): void
    {
        $id = $this->import->id;
        $tolerance = (float) ($this->config['mapping']['overlap_tolerance_sqm'] ?? 1);

        // The same lot twice in one file (in CAD, an outline and its hatch): the first row is kept.
        DB::update(<<<'SQL'
            update parcel_import_rows r set level = 'skipped', action = 'skip',
                messages = r.messages || jsonb_build_array(jsonb_build_object('level', 'info',
                    'text', format('The same shape as row %s, which is imported instead.', d.first_row)))
            from (
                select a.id, min(b.row_no) as first_row
                from parcel_import_rows a
                join parcel_import_rows b on b.parcel_import_id = a.parcel_import_id and b.row_no < a.row_no and b.geom && a.geom
                where a.parcel_import_id = ? and a.level is null and b.level is null and a.geom is not null
                  and ST_Area(ST_Intersection(a.geom, b.geom)::geography) >= ? * greatest(a.area_sqm, b.area_sqm)
                group by a.id
            ) d
            where d.id = r.id
            SQL, [$id, self::SAME_SHAPE]);

        DB::update(<<<'SQL'
            update parcel_import_rows r set level = 'error', action = 'skip',
                messages = r.messages || jsonb_build_array(jsonb_build_object('level', 'error',
                    'text', format('This shape is already on the map as %s. Was the file imported before?', coalesce('PIN ' || m.pin, 'draft parcel #' || m.id))))
            from parcel_import_rows r2
            cross join lateral (
                select p.id, p.pin from parcels p
                where p.lgu_id = r2.lgu_id and p.retired_at is null and p.geom && r2.geom and ST_Intersects(p.geom, r2.geom)
                  and ST_Area(ST_Intersection(p.geom, r2.geom)::geography) >= ? * greatest(r2.area_sqm, p.area_sqm)
                limit 1
            ) m
            where r2.id = r.id and r.parcel_import_id = ? and r.level is null and r.action is null and r.geom is not null
            SQL, [self::SAME_SHAPE, $id]);

        DB::update(<<<'SQL'
            update parcel_import_rows r set messages = r.messages || o.found
            from (
                select r.id, jsonb_agg(jsonb_build_object('level', 'warning', 'text',
                    format('Overlaps %s by %s m².', coalesce('PIN ' || p.pin, 'draft parcel #' || p.id),
                        round(ST_Area(ST_Intersection(p.geom, r.geom)::geography)::numeric, 1))) order by p.id) as found
                from parcel_import_rows r
                join parcels p on p.lgu_id = r.lgu_id and p.retired_at is null and p.geom && r.geom and p.id is distinct from r.parcel_id
                where r.parcel_import_id = ? and r.level is null and r.geom is not null
                  and ST_Intersects(p.geom, r.geom) and ST_Area(ST_Intersection(p.geom, r.geom)::geography) > ?
                group by r.id
            ) o
            where o.id = r.id
            SQL, [$id, $tolerance]);

        DB::update(<<<'SQL'
            update parcel_import_rows r set messages = r.messages || o.found
            from (
                select a.id, jsonb_agg(jsonb_build_object('level', 'warning', 'text',
                    format('Overlaps row %s of this file by %s m².', b.row_no,
                        round(ST_Area(ST_Intersection(a.geom, b.geom)::geography)::numeric, 1))) order by b.row_no) as found
                from parcel_import_rows a
                join parcel_import_rows b on b.parcel_import_id = a.parcel_import_id and b.id <> a.id and b.geom && a.geom
                where a.parcel_import_id = ? and a.level is null and b.level is null and a.geom is not null
                  and ST_Intersects(a.geom, b.geom) and ST_Area(ST_Intersection(a.geom, b.geom)::geography) > ?
                group by a.id
            ) o
            where o.id = r.id
            SQL, [$id, $tolerance]);
    }

    /** Attribute imports: the one parcel each row is about, and what would change on it. */
    private function matchParcels(): void
    {
        $by = ($this->import->options['match_by'] ?? 'pin') === 'lot_no' ? 'lot_no' : 'pin';

        DB::table('parcel_import_rows')->where('parcel_import_id', $this->import->id)->whereNull('level')
            ->orderBy('id')->select('id', 'values', 'messages')->chunkById(self::CHUNK, function ($rows) use ($by) {
                $decoded = $rows->map(fn ($r) => ['id' => $r->id, 'values' => json_decode($r->values, true), 'messages' => json_decode($r->messages, true)]);
                $keys = $decoded->pluck("values.{$by}")->filter()->unique()->values()->all();
                $parcels = DB::table('parcels as p')->leftJoin('owners as o', 'o.id', '=', 'p.owner_id')
                    ->where('p.lgu_id', $this->import->lgu_id)->whereIn("p.{$by}", $keys === [] ? [''] : $keys)
                    ->get(['p.id', 'p.pin', 'p.barangay_id', 'p.lot_no', 'p.block_no', 'p.survey_no', 'p.title_no', 'p.classification',
                        'p.titled_area_sqm', 'p.remarks', 'p.retired_at', 'o.name as owner'])
                    ->groupBy($by);

                foreach ($decoded as $row) {
                    $values = $row['values'];
                    $messages = $row['messages'];
                    $action = null;
                    $parcelId = null;
                    $key = $values[$by] ?? null;
                    $found = collect($key === null ? [] : ($parcels[$key] ?? []))
                        ->when(isset($values['barangay_id']), fn ($c) => $c->where('barangay_id', $values['barangay_id']));
                    $active = $found->whereNull('retired_at');
                    $label = $by === 'pin' ? 'PIN' : 'lot no.';

                    if ($key === null) {
                        if (! in_array('error', array_column($messages, 'level'), true)) {
                            $messages[] = ['level' => 'error', 'text' => "This row has no {$label} to find the parcel by."];
                        }
                    } elseif ($active->isEmpty()) {
                        $where = isset($values['barangay_id']) ? ' in '.$this->barangays[$values['barangay_id']]->name : '';
                        $messages[] = ['level' => 'error', 'text' => $found->isNotEmpty()
                            ? "The parcel with {$label} {$key} was replaced by a split or merge."
                            : "No parcel on the map has {$label} {$key}{$where}."];
                    } elseif ($active->count() > 1) {
                        $messages[] = ['level' => 'error', 'text' => "{$active->count()} parcels have lot no. {$key}. Add a barangay column, or match by PIN."];
                    } else {
                        $parcel = $active->first();
                        $parcelId = $parcel->id;
                        $changes = $this->changes($parcel, $values, $by);
                        $values['changes'] = (object) $changes;
                        if ($changes === []) {
                            $action = 'skip';
                            $messages[] = ['level' => 'info', 'text' => 'Nothing to change: the parcel already has these details.'];
                        } else {
                            $action = 'update';
                        }
                    }
                    DB::update('update parcel_import_rows set values = ?::jsonb, messages = ?::jsonb, action = ?, parcel_id = ?, level = ? where id = ?', [
                        json_encode((object) $values), json_encode($messages), $action, $parcelId, $action === 'skip' ? 'skipped' : null, $row['id'],
                    ]);
                }
            });
    }

    /**
     * Fields the row would change on the parcel: field => [now, new]. A PIN is never changed
     * from a spreadsheet (that needs PIN Assignment).
     *
     * @param  array<string, mixed>  $values
     * @return array<string, array{0: mixed, 1: mixed}>
     */
    private function changes(object $parcel, array $values, string $by): array
    {
        $changes = [];
        foreach (['lot_no', 'block_no', 'survey_no', 'title_no', 'classification', 'remarks', 'owner'] as $field) {
            if ($field === $by || ! array_key_exists($field, $values)) {
                continue;
            }
            $now = $parcel->{$field};
            $differs = $field === 'owner'
                ? mb_strtolower((string) $now) !== mb_strtolower((string) $values[$field])
                : (string) $now !== (string) $values[$field];
            if ($differs) {
                $changes[$field] = [$now, $values[$field]];
            }
        }
        if (isset($values['titled_area_sqm']) && ($parcel->titled_area_sqm === null || round((float) $parcel->titled_area_sqm, 2) !== round((float) $values['titled_area_sqm'], 2))) {
            $changes['titled_area_sqm'] = [$parcel->titled_area_sqm === null ? null : (float) $parcel->titled_area_sqm, $values['titled_area_sqm']];
        }

        return $changes;
    }

    /**
     * Sets each row's level from its messages and its action; returns the counts.
     *
     * @return array<string, int>
     */
    private function finish(): array
    {
        DB::update(<<<'SQL'
            update parcel_import_rows set
                level = case when messages @> '[{"level": "error"}]' then 'error'
                             when level = 'skipped' or action = 'skip' then 'skipped'
                             when messages @> '[{"level": "warning"}]' then 'warning' else 'ok' end,
                action = case when messages @> '[{"level": "error"}]' then 'skip' else coalesce(action, 'create') end
            where parcel_import_id = ? and coalesce(level, '') <> 'excluded'
            SQL, [$this->import->id]);

        $counts = ['rows' => 0, 'ok' => 0, 'warning' => 0, 'error' => 0, 'skipped' => 0, 'excluded' => 0, 'create' => 0, 'update' => 0];
        foreach (DB::select('select level, action, count(*) as n from parcel_import_rows where parcel_import_id = ? group by level, action', [$this->import->id]) as $r) {
            $counts['rows'] += $r->n;
            $counts[$r->level] = ($counts[$r->level] ?? 0) + $r->n;
            if (in_array($r->action, ['create', 'update'], true) && $r->level !== 'error') {
                $counts[$r->action] += $r->n;
            }
        }

        return $counts;
    }

    /**
     * Adds a message to rows still in play (with a shape) that match $where; an error also takes them out.
     *
     * @param  list<mixed>  $bindings
     * @param  list<mixed>  $textBindings
     */
    private function flag(string $where, array $bindings, string $level, string $textSql, array $textBindings = []): void
    {
        $out = $level === 'error' ? ", level = 'error', action = 'skip'" : '';
        DB::update("update parcel_import_rows set messages = messages || jsonb_build_array(jsonb_build_object('level', '{$level}', 'text', {$textSql})){$out}
            where parcel_import_id = ? and level is null and geom is not null and ({$where})", [...$textBindings, $this->import->id, ...$bindings]);
    }

    /**
     * Runs $map over rows still in play, chunk by chunk; it returns [values, messages to add].
     *
     * @param  callable(object): array{0: array<string, mixed>, 1: list<array{level: string, text: string}>}  $map
     */
    private function eachRow(callable $map): void
    {
        DB::table('parcel_import_rows')->where('parcel_import_id', $this->import->id)->whereNull('level')
            ->orderBy('id')->select('id', 'attributes', 'messages')->chunkById(self::CHUNK, function ($rows) use ($map) {
                $tuples = [];
                $bindings = [];
                foreach ($rows as $row) {
                    [$values, $messages] = $map($row);
                    $tuples[] = '(?::bigint, ?::jsonb, ?::jsonb)';
                    array_push($bindings, $row->id, json_encode((object) $values), json_encode([...json_decode($row->messages, true), ...$messages]));
                }
                DB::update('update parcel_import_rows r set values = v.values, messages = v.messages from (values '.implode(',', $tuples).') as v(id, values, messages) where r.id = v.id', $bindings);
                $this->import->increment('progress', count($tuples));
            });
    }

    private function barangayId(string $name): ?int
    {
        $digits = preg_replace('/\D/', '', $name) ?? '';
        if (strlen($digits) >= 9 && isset($this->barangayKeys[$digits])) {
            return $this->barangayKeys[$digits];
        }
        foreach (self::barangayKeys($name) as $key) {
            if (isset($this->barangayKeys[$key])) {
                return $this->barangayKeys[$key];
            }
        }

        return null;
    }

    /** @return list<string> */
    private static function barangayKeys(string $name): array
    {
        return array_values(array_unique(array_filter([
            'n:'.PsgcBarangayFile::normalizeName($name),
            'k:'.LegacyGisImport::barangayKey(preg_replace('/^\s*(brgy|bgy|barangay)\.?\s+/i', '', $name) ?? $name),
        ], fn ($k) => strlen($k) > 2)));
    }
}
