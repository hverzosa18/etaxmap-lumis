<?php

namespace App\Http\Controllers;

use App\Domain\Gis\SectionTracer;
use App\Models\Section;
use App\Models\User;
use Clickbar\Magellan\Data\Geometries\MultiPolygon;
use Clickbar\Magellan\Data\Geometries\Polygon;
use Clickbar\Magellan\IO\Parser\Geojson\GeojsonParser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Tax map sections (plan Day 39): the index map divisions inside each barangay. The section
 * number is part of the PIN; parcels keep it in parcels.section.
 */
class SectionController extends Controller
{
    /** Sections with how many parcels each holds; filter with barangay_id. */
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Section::class);
        $data = $request->validate(['barangay_id' => ['nullable', 'integer']]);

        $rows = Section::query()
            ->join('barangays as b', 'b.id', '=', 'sections.barangay_id')
            ->when(isset($data['barangay_id']), fn ($q) => $q->where('sections.barangay_id', $data['barangay_id']))
            ->select('sections.id', 'sections.barangay_id', 'b.name as barangay_name', 'sections.number', 'sections.name', 'sections.boundary_source', 'sections.updated_at')
            ->selectRaw('sections.boundary is not null as has_boundary')
            ->selectRaw('(select count(*) from parcels p where p.barangay_id = sections.barangay_id and p.section = sections.number and p.retired_at is null) as parcels')
            ->selectRaw('(select count(*) from parcels p where p.barangay_id = sections.barangay_id and p.section = sections.number and p.retired_at is null and p.pin is null) as without_pin')
            ->orderBy('b.name')->orderBy('sections.number')
            ->get();

        return response()->json(['data' => $rows->map(fn (Section $s) => self::row($s))]);
    }

    /** Section outlines as GeoJSON, for the Tax Map's section layer. */
    public function map(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Section::class);

        $features = Section::query()->whereNotNull('boundary')
            ->select('id', 'barangay_id', 'number', 'name', 'boundary_source')
            ->selectRaw('ST_AsGeoJSON(ST_Multi(ST_SimplifyPreserveTopology(boundary, 0.000003)), 6) as geometry')
            ->orderBy('barangay_id')->orderBy('number')
            ->get()
            ->map(fn (Section $s) => [
                'type' => 'Feature',
                'id' => $s->id,
                'properties' => [
                    'id' => $s->id, 'barangay_id' => $s->barangay_id, 'number' => $s->number, 'name' => $s->name,
                    'provisional' => $s->boundary_source === 'traced',
                ],
                'geometry' => json_decode((string) $s->getAttribute('geometry'), true),
            ]);

        return response()->json(['type' => 'FeatureCollection', 'features' => $features]);
    }

    /** One section with its outline, for editing it. */
    public function show(Section $section): JsonResponse
    {
        Gate::authorize('viewAny', Section::class);
        $geometry = DB::scalar('select ST_AsGeoJSON(boundary, 9) from sections where id = ?', [$section->id]);

        return response()->json(['data' => [...self::row($section->load('barangay:id,name')), 'geometry' => $geometry ? json_decode((string) $geometry, true) : null]]);
    }

    public function store(Request $request): JsonResponse
    {
        Gate::authorize('create', Section::class);
        /** @var User $user */
        $user = $request->user();
        $data = $request->validate([
            'barangay_id' => ['required', 'integer', Rule::exists('barangays', 'id')->where('lgu_id', $user->lgu_id)],
            'number' => ['required', 'integer', 'min:1', 'max:9999',
                Rule::unique('sections', 'number')->where('barangay_id', $request->input('barangay_id'))],
            ...self::rules(),
        ], ['number.unique' => 'This barangay already has a section with this number.']);

        $section = Section::create([
            'barangay_id' => $data['barangay_id'],
            'number' => $data['number'],
            'name' => $data['name'] ?? null,
            ...self::boundary($data),
        ]);
        self::repair($section);

        return $this->show($section->refresh())->setStatusCode(201);
    }

    /** Rename the section or change its outline (a drawn outline replaces a traced one). */
    public function update(Request $request, Section $section): JsonResponse
    {
        Gate::authorize('update', $section);
        $data = $request->validate(self::rules());
        $section->fill(['name' => array_key_exists('name', $data) ? $data['name'] : $section->name, ...self::boundary($data)])->save();
        self::repair($section);

        return $this->show($section->refresh());
    }

    /** Only a section no parcel is in can be removed. */
    public function destroy(Section $section): JsonResponse
    {
        Gate::authorize('delete', $section);
        $used = DB::table('parcels')->where('barangay_id', $section->barangay_id)->where('section', $section->number)->whereNull('retired_at')->count();
        abort_if($used > 0, 422, "Section {$section->number} still has {$used} ".($used === 1 ? 'parcel' : 'parcels').'. Move them to another section first.');
        $section->delete();

        return response()->json(null, 204);
    }

    /** Creates sections from the parcels' section numbers and traces missing outlines. */
    public function trace(Request $request): JsonResponse
    {
        Gate::authorize('create', Section::class);
        /** @var User $user */
        $user = $request->user();
        abort_if($user->lgu === null, 422, 'Your account has no LGU.');

        return response()->json(['data' => SectionTracer::run($user->lgu)]);
    }

    /** @return array<string, mixed> */
    private static function rules(): array
    {
        return [
            'name' => ['sometimes', 'nullable', 'string', 'max:100'],
            'geometry' => ['sometimes', 'nullable', 'array'],
            'geometry.type' => ['required_with:geometry', Rule::in(['Polygon', 'MultiPolygon'])],
            'geometry.coordinates' => ['required_with:geometry', 'array', 'min:1'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function boundary(array $data): array
    {
        if (! array_key_exists('geometry', $data)) {
            return [];
        }
        if ($data['geometry'] === null) {
            return ['boundary' => null, 'boundary_source' => null];
        }
        $parsed = app(GeojsonParser::class)->parse($data['geometry']);

        return ['boundary' => $parsed instanceof Polygon ? MultiPolygon::make([$parsed], 4326) : $parsed, 'boundary_source' => 'drawn'];
    }

    /** Self-intersections and the like are repaired, keeping the polygon parts. */
    private static function repair(Section $section): void
    {
        DB::update('update sections set boundary = ST_Multi(ST_CollectionExtract(ST_MakeValid(ST_SetSRID(boundary, 4326)), 3))
            where id = ? and boundary is not null', [$section->id]);
    }

    /** @return array<string, mixed> */
    private static function row(Section $s): array
    {
        return [
            'id' => $s->id,
            'barangay_id' => $s->barangay_id,
            'barangay' => $s->getAttribute('barangay_name') ?? $s->barangay?->name,
            'number' => $s->number,
            'name' => $s->name,
            'has_boundary' => (bool) ($s->getAttribute('has_boundary') ?? $s->boundary !== null),
            'boundary_source' => $s->boundary_source,
            'parcels' => (int) ($s->getAttribute('parcels') ?? 0),
            'without_pin' => (int) ($s->getAttribute('without_pin') ?? 0),
        ];
    }
}
