<?php

namespace App\Http\Requests;

use App\Domain\Gis\OverlapChecker;
use App\Domain\Gis\PostGis;
use App\Domain\Lgus\LguConfig;
use App\Models\Parcel;
use App\Models\User;
use Clickbar\Magellan\Data\Geometries\MultiPolygon;
use Clickbar\Magellan\Data\Geometries\Polygon;
use Clickbar\Magellan\IO\Parser\Geojson\GeojsonParser;
use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Creating or changing a parcel (plan Days 18-19). The PIN must fit the LGU's PIN format and
 * be unique in the LGU; the class must be one of the LGU's; the shape must be a polygon in
 * the Philippines. Invalid shapes are accepted and repaired by the database, with a warning.
 *
 * Drawn parcels (plan Days 31 and 34): a new parcel with a shape may leave out its barangay,
 * which is then taken from the barangay outline the shape lies in, and its class. A shape that
 * overlaps other parcels by more than the LGU's tolerance is refused, with the overlaps in the
 * response, unless accept_overlaps is true.
 */
class SaveParcelRequest extends FormRequest
{
    /** Roughly the Philippines, with a margin, in WGS 84. */
    private const BOUNDS = ['min_lng' => 114.0, 'max_lng' => 127.5, 'min_lat' => 4.0, 'max_lat' => 22.0];

    /** Set when the shape was invalid and the database will repair it. */
    public ?string $geometryRepairReason = null;

    /** @var list<array{parcel_id: int, pin: string|null, overlap_sqm: float, geometry: array<string, mixed>}> */
    public array $overlaps = [];

    /** Taken from the barangay outline when a new drawn parcel names no barangay. */
    private ?int $detectedBarangayId = null;

    /** Taken from the section outline when a new drawn parcel names no section (plan Day 39). */
    private ?int $detectedSection = null;

    public function authorize(): bool
    {
        /** @var User $user */
        $user = $this->user();
        $parcel = $this->route('parcel');

        // prepareForValidation has already formatted the PIN, so "13714..." equals "137-14-...".
        $changesPin = $this->has('pin') && $this->input('pin') !== ($parcel instanceof Parcel ? $parcel->pin : null);
        if ($changesPin && ! $user->can('overridePin', Parcel::class)) {
            return false;
        }
        if (! $parcel instanceof Parcel) {
            return $user->can('create', Parcel::class);
        }
        if ($this->has('geometry') && ! $user->can('updateGeometry', $parcel)) {
            return false;
        }

        return $user->can('update', $parcel);
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('pin')) && trim($this->input('pin')) !== '') {
            $this->merge(['pin' => LguConfig::formatPin($this->input('pin'), $this->config()) ?? trim($this->input('pin'))]);
        }
        if ($this->input('pin') === '') {
            $this->merge(['pin' => null]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $config = $this->config();
        $parcel = $this->route('parcel');
        $lguId = $this->user()?->lgu_id;

        return [
            'version' => [$parcel instanceof Parcel ? 'required' : 'prohibited', 'integer'],
            'barangay_id' => [$parcel instanceof Parcel ? 'sometimes' : 'required_without:geometry', 'integer', Rule::exists('barangays', 'id')->where('lgu_id', $lguId)],
            'pin' => ['nullable', 'string', 'regex:'.LguConfig::pinPattern($config),
                Rule::unique('parcels', 'pin')->where('lgu_id', $lguId)->ignore($parcel instanceof Parcel ? $parcel->id : null)],
            'section' => ['nullable', 'integer', 'min:0', 'max:9999'],
            'lot_no' => ['nullable', 'string', 'max:50'],
            'block_no' => ['nullable', 'string', 'max:50'],
            'survey_no' => ['nullable', 'string', 'max:100'],
            'title_no' => ['nullable', 'string', 'max:100'],
            'owner_id' => ['nullable', 'integer', Rule::exists('owners', 'id')->where('lgu_id', $lguId)],
            // A new parcel needs a class unless it is drawn (a draft is often classified later).
            'classification' => [$parcel instanceof Parcel ? 'sometimes' : 'required_without:geometry', 'nullable', 'string', Rule::in(LguConfig::classificationCodes($config))],
            'accept_overlaps' => ['sometimes', 'boolean'],
            'titled_area_sqm' => ['nullable', 'numeric', 'gt:0', 'max:999999999'],
            'assessment_status' => ['sometimes', Rule::in(array_diff(Parcel::ASSESSMENT_STATUSES, ['assessed']))],
            'remarks' => ['nullable', 'string', 'max:2000'],
            'geometry' => ['nullable', 'array'],
            'geometry.type' => ['required_with:geometry', Rule::in(['Polygon', 'MultiPolygon'])],
            'geometry.coordinates' => ['required_with:geometry', 'array', 'min:1'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'pin.regex' => 'The PIN does not match your LGU\'s PIN format, e.g. '.LguConfig::pinExample($this->config()).'.',
            'pin.unique' => 'Another parcel already has this PIN.',
            'classification.in' => 'Choose one of your LGU\'s classification codes.',
            'assessment_status.in' => 'Assessment status can be draft, unassessed or for appraisal. A parcel becomes assessed when its FAAS is approved.',
            'version.required' => 'Send the parcel\'s version, so changes made by someone else are not overwritten.',
            'geometry.type.in' => 'The shape must be a polygon.',
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator) {
            $geometry = $this->input('geometry');
            if (! is_array($geometry) || $validator->errors()->has('geometry*')) {
                return;
            }
            $info = app(PostGis::class)->inspect($geometry);
            if ($info === null) {
                $validator->errors()->add('geometry', 'The shape could not be read. Send a GeoJSON Polygon or MultiPolygon in longitude/latitude (WGS 84).');

                return;
            }
            $b = self::BOUNDS;
            if ($info['min_lng'] < $b['min_lng'] || $info['max_lng'] > $b['max_lng'] || $info['min_lat'] < $b['min_lat'] || $info['max_lat'] > $b['max_lat']) {
                $validator->errors()->add('geometry', 'The shape is outside the Philippines. Check that coordinates are longitude, latitude in WGS 84.');

                return;
            }
            if ($info['points'] > 5000) {
                $validator->errors()->add('geometry', 'The shape has too many points (over 5,000). Simplify it first.');

                return;
            }
            if (! $info['valid']) {
                $this->geometryRepairReason = $info['reason'];
            }

            $lguId = (int) $this->user()?->lgu_id;
            $parcel = $this->route('parcel');
            if (! $parcel instanceof Parcel && ! $this->filled('barangay_id')) {
                $this->detectedBarangayId = OverlapChecker::barangayFor($lguId, $geometry);
                if ($this->detectedBarangayId === null) {
                    $validator->errors()->add('barangay_id', 'Choose the barangay: the shape is not inside any barangay outline.');
                }
            }
            $barangayId = $this->filled('barangay_id') ? (int) $this->input('barangay_id') : $this->detectedBarangayId;
            if (! $parcel instanceof Parcel && $barangayId !== null && ! $this->filled('section') && ! $this->filled('pin')) {
                $this->detectedSection = OverlapChecker::sectionFor($lguId, $barangayId, $geometry);
            }

            if (! $this->boolean('accept_overlaps')) {
                $tolerance = self::overlapTolerance($this->config());
                $this->overlaps = OverlapChecker::find($lguId, $geometry, $parcel instanceof Parcel ? $parcel->id : null, $tolerance);
                if ($this->overlaps !== []) {
                    $first = $this->overlaps[0];
                    $validator->errors()->add('geometry', sprintf(
                        'The shape overlaps %d %s by more than %s m² (most: %s m² with %s). Check the highlighted areas, then fix the shape or save anyway.',
                        count($this->overlaps), count($this->overlaps) === 1 ? 'parcel' : 'parcels', rtrim(rtrim(number_format($tolerance, 2), '0'), '.'),
                        number_format($first['overlap_sqm'], 1), $first['pin'] ?? 'a parcel without a PIN',
                    ));
                }
            }
        }];
    }

    /**
     * Overlaps up to this many m² are ignored (LGU config mapping.overlap_tolerance_sqm).
     *
     * @param  array<string, mixed>  $config  resolved config
     */
    public static function overlapTolerance(array $config): float
    {
        return (float) ($config['mapping']['overlap_tolerance_sqm'] ?? 1.0);
    }

    /** The overlaps go back with the errors, so the map can highlight them. */
    protected function failedValidation(ValidatorContract $validator): void
    {
        if ($this->overlaps === []) {
            parent::failedValidation($validator);
        }

        throw new HttpResponseException(response()->json([
            'message' => $validator->errors()->first(),
            'errors' => $validator->errors()->toArray(),
            'overlaps' => OverlapChecker::featureCollection($this->overlaps),
        ], 422));
    }

    /**
     * The validated fields, with the shape as a MultiPolygon and the section read from the PIN.
     *
     * @return array<string, mixed>
     */
    public function parcelData(): array
    {
        $data = $this->safe()->except(['version', 'geometry', 'accept_overlaps']);
        if ($this->detectedBarangayId !== null) {
            $data['barangay_id'] = $this->detectedBarangayId;
        }
        if ($this->detectedSection !== null) {
            $data['section'] = $this->detectedSection;
        }

        if ($this->has('geometry')) {
            $geometry = $this->input('geometry');
            if ($geometry === null) {
                $data['geom'] = null;
            } else {
                $parsed = app(GeojsonParser::class)->parse($geometry);
                $data['geom'] = $parsed instanceof Polygon ? MultiPolygon::make([$parsed], 4326) : $parsed;
            }
        }
        if (! empty($data['pin'])) {
            $data['section'] = LguConfig::sectionFromPin($data['pin'], $this->config()) ?? ($data['section'] ?? null);
        }

        return $data;
    }

    /** @return array<string, mixed> */
    private function config(): array
    {
        return LguConfig::resolve($this->user()?->lgu?->config);
    }
}
