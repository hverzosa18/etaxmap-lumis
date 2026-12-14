<?php

namespace App\Domain\Print;

use App\Domain\Lgus\LguConfig;
use App\Models\Lgu;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * A printed tax map sheet (plan Day 51): the parcels, barangays and sections around the
 * requested view, drawn as SVG in the local UTM zone at a standard map scale, with what the
 * title block, legend, north arrow and scale bar need.
 *
 * Shapes are projected and simplified in PostGIS (to a tenth of a millimetre on paper), so the
 * sheet is sharp at any paper size and needs no internet map tiles.
 */
class MapSheet
{
    /** Paper sizes in millimetres, portrait. "Long" is the 8.5 × 13 in long bond paper used in PH offices. */
    public const PAPERS = [
        'a4' => ['label' => 'A4', 'w' => 210.0, 'h' => 297.0],
        'a3' => ['label' => 'A3', 'w' => 297.0, 'h' => 420.0],
        'long' => ['label' => 'Long bond (8.5 × 13 in)', 'w' => 215.9, 'h' => 330.2],
        'letter' => ['label' => 'Letter (8.5 × 11 in)', 'w' => 215.9, 'h' => 279.4],
    ];

    /** Map scales offered (1:n), the usual ones for tax maps and index maps. */
    public const SCALES = [250, 500, 1000, 1250, 2000, 2500, 4000, 5000, 10000, 12500, 20000, 25000, 50000];

    /** Page margin and the height of the title block under the map, in millimetres. */
    public const MARGIN = 10;

    public const TITLE_BLOCK = 44;

    /** Most parcels drawn on one sheet; more would make an unreadable sheet and a huge PDF. */
    public const MAX_PARCELS = 25000;

    /** Parcels at least this big on paper (mm²) get their number written on them. */
    private const LABEL_MIN_MM2 = 30;

    private const UNCLASSIFIED = '#DDDDDD';

    private float $pageW;

    private float $pageH;

    /**
     * @param  array{0: float, 1: float, 2: float, 3: float}  $bbox  the view to print, WGS 84
     * @param  array{paper: string, orientation: string, scale: int|null, color_by: string, barangay_id: int|null, labels: bool, with_tax: bool}  $options
     */
    public function __construct(private Lgu $lgu, private array $bbox, private array $options)
    {
        $paper = self::PAPERS[$options['paper']] ?? throw new InvalidArgumentException('Unknown paper size.');
        [$this->pageW, $this->pageH] = $options['orientation'] === 'landscape' ? [$paper['h'], $paper['w']] : [$paper['w'], $paper['h']];
    }

    /** @return array{0: float, 1: float} page width and height, mm */
    public function page(): array
    {
        return [$this->pageW, $this->pageH];
    }

    /** @return array{0: float, 1: float} width and height of the map frame on paper, mm */
    public function frame(): array
    {
        return [$this->pageW - 2 * self::MARGIN, $this->pageH - 2 * self::MARGIN - self::TITLE_BLOCK];
    }

    /** EPSG code of the UTM zone (WGS 84, north) at a longitude. Most of the Philippines is zone 51. */
    public static function utmSrid(float $lng): int
    {
        return 32600 + max(1, min(60, (int) floor(($lng + 180) / 6) + 1));
    }

    /** The smallest standard scale at which the whole view fits the frame (or the largest offered). */
    public static function fitScale(float $widthM, float $heightM, float $frameWmm, float $frameHmm): int
    {
        $needed = max($widthM / ($frameWmm / 1000), $heightM / ($frameHmm / 1000));
        foreach (self::SCALES as $scale) {
            if ($scale >= $needed * 0.98) {
                return $scale;
            }
        }

        return self::SCALES[array_key_last(self::SCALES)];
    }

    /**
     * A scale bar length (metres) of 1, 2 or 5 × 10ⁿ that fits its box in the title block (a
     * fifth of the frame at most).
     */
    public static function scaleBarMetres(int $scale, float $frameWmm): int
    {
        $maxMm = min($frameWmm / 5, $frameWmm * 0.2 - 16);
        $target = max(1, $maxMm * $scale / 1000);
        $pow = 10 ** floor(log10($target));
        foreach ([5, 2, 1] as $step) {
            if ($step * $pow <= $target) {
                return (int) max(1, $step * $pow);
            }
        }

        return (int) max(1, $pow);
    }

    /** @return array<string, mixed> everything the Blade template needs */
    public function build(): array
    {
        [$minLng, $minLat, $maxLng, $maxLat] = $this->bbox;
        $srid = self::utmSrid(($minLng + $maxLng) / 2);
        [$fw, $fh] = $this->frame();

        // The view in metres: its size decides the scale, its centre the sheet's centre.
        $view = DB::selectOne(
            'select ST_XMin(e) as minx, ST_YMin(e) as miny, ST_XMax(e) as maxx, ST_YMax(e) as maxy
             from (select ST_Transform(ST_MakeEnvelope(?, ?, ?, ?, 4326), ?::int) as e) v',
            [$minLng, $minLat, $maxLng, $maxLat, $srid],
        );
        $scale = $this->options['scale'] ?? self::fitScale($view->maxx - $view->minx, $view->maxy - $view->miny, $fw, $fh);
        $cx = ($view->minx + $view->maxx) / 2;
        $cy = ($view->miny + $view->maxy) / 2;
        $halfW = $fw / 1000 * $scale / 2;
        $halfH = $fh / 1000 * $scale / 2;
        $env = [$cx - $halfW, $cy - $halfH, $cx + $halfW, $cy + $halfH];
        $m = $scale / 1000; // metres on the ground per millimetre of paper
        $tolerance = round(0.1 * $m, 3);

        $parcels = $this->parcels($env, $srid, $tolerance, $m);
        $config = LguConfig::resolve($this->lgu->config);
        [$legend, $parcels] = $this->colour($parcels, $config);

        $centre = DB::selectOne(
            'select ST_X(p) as lng, ST_Y(p) as lat from (select ST_Transform(ST_SetSRID(ST_MakePoint(?, ?), ?::int), 4326) as p) c',
            [$cx, $cy, $srid],
        );
        $bar = self::scaleBarMetres($scale, $fw);

        return [
            'page_w' => $this->pageW,
            'page_h' => $this->pageH,
            'paper_label' => self::PAPERS[$this->options['paper']]['label'],
            'frame_w' => $fw,
            'frame_h' => $fh,
            'margin' => self::MARGIN,
            'title_block' => self::TITLE_BLOCK,
            'scale' => $scale,
            'm' => $m,
            'view_box' => sprintf('%.2f %.2f %.2f %.2f', $env[0], -$env[3], $env[2] - $env[0], $env[3] - $env[1]),
            'zone' => $srid - 32600,
            'centre' => ['lat' => (float) $centre->lat, 'lng' => (float) $centre->lng],
            'parcels' => $parcels,
            'barangays' => $this->barangays($env, $srid, $tolerance),
            'sections' => $this->sections($env, $srid, $tolerance),
            'legend' => $legend,
            'legend_title' => ['cls' => 'Classification', 'assess' => 'Assessment status', 'tax' => 'Tax status'][$this->options['color_by']] ?? '',
            'bar_m' => $bar,
            'bar_mm' => $bar / $m,
        ];
    }

    /**
     * @param  array{0: float, 1: float, 2: float, 3: float}  $env
     * @return list<array<string, mixed>>
     */
    private function parcels(array $env, int $srid, float $tolerance, float $m): array
    {
        $bindings = [...$env, $srid, $srid, $this->lgu->id, $this->lgu->id];
        $barangay = '';
        if ($this->options['barangay_id']) {
            $barangay = 'and p.barangay_id = ?';
            $bindings[] = $this->options['barangay_id'];
        }
        $limit = self::MAX_PARCELS + 1;
        $rows = DB::select(
            "select p.pin, p.classification, p.assessment_status, p.tax_status,
                    ST_AsSVG(ST_SimplifyPreserveTopology(t.shape, {$tolerance}), 0, 2) as d,
                    ST_X(ST_PointOnSurface(t.shape)) as lx, -ST_Y(ST_PointOnSurface(t.shape)) as ly,
                    ST_Area(t.shape) as area
             from (select ST_MakeEnvelope(?, ?, ?, ?, ?::int) as g, ?::int as srid) e
             -- The spatial index, despite row-level security (migration 2026_12_29_000100).
             cross join lateral app_parcel_ids_in_box(?, ST_Transform(e.g, 4326)) as hit(id)
             join parcels p on p.id = hit.id
             cross join lateral (select ST_Transform(p.geom, e.srid) as shape) t
             where p.lgu_id = ? and p.retired_at is null and p.geom is not null {$barangay}
               and ST_Intersects(t.shape, e.g)
             order by p.id limit {$limit}",
            $bindings,
        );
        if (count($rows) > self::MAX_PARCELS) {
            throw new InvalidArgumentException('More than '.number_format(self::MAX_PARCELS).' parcels would be on this sheet. Zoom in, or choose a larger scale (a smaller number after 1:).');
        }
        $labelMinM2 = self::LABEL_MIN_MM2 * $m * $m;

        return array_map(fn ($r) => [
            'd' => (string) $r->d,
            'pin' => $r->pin,
            'classification' => $r->classification,
            'assessment_status' => $r->assessment_status,
            'tax_status' => $this->options['with_tax'] ? $r->tax_status : null,
            // The parcel number: the last group of digits of the PIN.
            'label' => $this->options['labels'] && $r->pin && $r->area >= $labelMinM2 ? (string) preg_replace('/^.*\D/', '', $r->pin) : null,
            'lx' => (float) $r->lx,
            'ly' => (float) $r->ly,
        ], $rows);
    }

    /**
     * Fill colour per parcel, and the legend of the colours used, with counts.
     *
     * @param  list<array<string, mixed>>  $parcels
     * @param  array<string, mixed>  $config
     * @return array{0: list<array{label: string, color: string, count: int}>, 1: list<array<string, mixed>>}
     */
    private function colour(array $parcels, array $config): array
    {
        $by = $this->options['color_by'];
        /** @var list<array{code: string, name: string, color: string}> $classes */
        $classes = $config['classifications'];
        /** @var array{assessment: array<string, string>, tax: array<string, string>} $colors */
        $colors = $config['map_colors'];
        $entries = match ($by) {
            'cls' => [
                ...array_map(fn ($c) => [$c['code'], "{$c['name']} ({$c['code']})", $c['color']], $classes),
                ['', 'Not classified', self::UNCLASSIFIED],
            ],
            'assess' => [
                ['assessed', 'Assessed', $colors['assessment']['assessed']],
                ['for_appraisal', 'For appraisal', $colors['assessment']['for_appraisal']],
                ['unassessed', 'Unassessed', $colors['assessment']['unassessed']],
                ['draft', 'Draft', $colors['assessment']['draft']],
            ],
            default => [
                ['paid', 'Paid', $colors['tax']['paid']],
                ['unpaid', 'Unpaid', $colors['tax']['unpaid']],
                ['delinquent', 'Delinquent', $colors['tax']['delinquent']],
                ['none', 'No record', $colors['tax']['none']],
            ],
        };
        $byKey = [];
        foreach ($entries as [$key, $label, $color]) {
            $byKey[$key] = ['label' => $label, 'color' => $color, 'count' => 0];
        }
        $fallback = (string) array_key_last($byKey);
        foreach ($parcels as $i => $p) {
            $key = (string) match ($by) {
                'cls' => $p['classification'] ?? '',
                'assess' => $p['assessment_status'] ?? 'draft',
                default => $p['tax_status'] ?? 'none',
            };
            $key = isset($byKey[$key]) ? $key : $fallback;
            $byKey[$key]['count']++;
            $parcels[$i]['fill'] = $byKey[$key]['color'];
        }

        return [array_values(array_filter($byKey, fn ($e) => $e['count'] > 0)), $parcels];
    }

    /**
     * Barangay outlines, with a name point inside the part on the sheet.
     *
     * @param  array{0: float, 1: float, 2: float, 3: float}  $env
     * @return list<array{name: string, d: string, lx: float|null, ly: float|null}>
     */
    private function barangays(array $env, int $srid, float $tolerance): array
    {
        $rows = DB::select(
            "select b.name,
                    ST_AsSVG(ST_SimplifyPreserveTopology(ST_Transform(b.boundary, e.srid), {$tolerance}), 0, 2) as d,
                    ST_X(ST_PointOnSurface(c.shape)) as lx, -ST_Y(ST_PointOnSurface(c.shape)) as ly
             from (select ST_MakeEnvelope(?, ?, ?, ?, ?::int) as g, ?::int as srid) e
             join barangays b on b.boundary && ST_Transform(e.g, 4326)
             cross join lateral (select ST_Intersection(ST_Transform(b.boundary, e.srid), e.g) as shape) c
             where b.lgu_id = ? and not ST_IsEmpty(c.shape)
             order by b.name",
            [...$env, $srid, $srid, $this->lgu->id],
        );

        return array_map(fn ($r) => [
            'name' => (string) $r->name,
            'd' => (string) $r->d,
            'lx' => $r->lx === null ? null : (float) $r->lx,
            'ly' => $r->ly === null ? null : (float) $r->ly,
        ], $rows);
    }

    /**
     * Tax map section outlines.
     *
     * @param  array{0: float, 1: float, 2: float, 3: float}  $env
     * @return list<array{label: string, d: string}>
     */
    private function sections(array $env, int $srid, float $tolerance): array
    {
        $rows = DB::select(
            "select s.number, ST_AsSVG(ST_SimplifyPreserveTopology(ST_Transform(s.boundary, e.srid), {$tolerance}), 0, 2) as d
             from (select ST_MakeEnvelope(?, ?, ?, ?, ?::int) as g, ?::int as srid) e
             join sections s on s.boundary && ST_Transform(e.g, 4326)
             where s.lgu_id = ?
             order by s.id",
            [...$env, $srid, $srid, $this->lgu->id],
        );

        return array_map(fn ($r) => ['label' => sprintf('S%02d', $r->number), 'd' => (string) $r->d], $rows);
    }
}
