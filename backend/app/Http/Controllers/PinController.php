<?php

namespace App\Http\Controllers;

use App\Domain\Lgus\LguConfig;
use App\Domain\Parcels\Retirement;
use App\Domain\Pins\PinGenerator;
use App\Domain\Pins\PinUnavailable;
use App\Models\Parcel;
use App\Models\PinRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * PIN assignment (plan Days 38 and 40): parcels waiting for a PIN with the PIN each would get,
 * assigning the next PIN, PINs typed by hand (an Assessor sets them, others ask an Assessor),
 * and PINs retired by splits and merges.
 */
class PinController extends Controller
{
    /** Parcels in use without a PIN, by barangay and section, each with its suggested PIN. */
    public function pending(Request $request): JsonResponse
    {
        Gate::authorize('assignPin', Parcel::class);
        $data = $request->validate([
            'barangay_id' => ['nullable', 'integer'],
            'section' => ['nullable', 'integer'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $page = Parcel::query()->active()->whereNull('pin')
            ->with(['barangay:id,name,pin_codes', 'owner:id,name'])
            ->when(isset($data['barangay_id']), fn (Builder $q) => $q->where('barangay_id', $data['barangay_id']))
            ->when(isset($data['section']), fn (Builder $q) => $q->where('section', $data['section']))
            ->orderBy('barangay_id')->orderByRaw('section nulls last')->orderBy('id')
            ->cursorPaginate((int) ($data['per_page'] ?? 100))
            ->withQueryString();

        $suggestions = $this->generator($request)->suggestMany($page->items());
        $requests = PinRequest::query()->where('status', 'pending')->whereIn('parcel_id', collect($page->items())->pluck('id'))
            ->get(['id', 'parcel_id', 'pin'])->keyBy('parcel_id');

        return response()->json([
            'data' => collect($page->items())->map(fn (Parcel $p) => [
                'id' => $p->id,
                'barangay' => ['id' => $p->barangay->id, 'name' => $p->barangay->name],
                'section' => $p->section,
                'lot_no' => $p->lot_no,
                'owner' => $p->owner ? ['id' => $p->owner->id, 'name' => $p->owner->name] : null,
                'area_sqm' => $p->area_sqm,
                'has_geometry' => $p->geom !== null,
                'assessment_status' => $p->assessment_status,
                'suggested_pin' => $suggestions[$p->id]['pin'],
                'missing' => $suggestions[$p->id]['missing'],
                'request' => isset($requests[$p->id]) ? ['id' => $requests[$p->id]->id, 'pin' => $requests[$p->id]->pin] : null,
                'version' => $p->version,
            ])->values(),
            'meta' => [
                'next_cursor' => $page->nextCursor()?->encode(),
                'total' => Parcel::query()->active()->whereNull('pin')
                    ->when(isset($data['barangay_id']), fn (Builder $q) => $q->where('barangay_id', $data['barangay_id']))
                    ->when(isset($data['section']), fn (Builder $q) => $q->where('section', $data['section']))
                    ->count(),
            ],
        ]);
    }

    /** POST /parcels/{parcel}/pin: gives the parcel the next PIN. */
    public function assign(Request $request, Parcel $parcel): JsonResponse
    {
        Gate::authorize('view', $parcel);
        Gate::authorize('assignPin', Parcel::class);
        try {
            $pin = $this->generator($request)->assign($parcel);
        } catch (PinUnavailable $e) {
            throw ValidationException::withMessages(['pin' => $e->getMessage()]);
        }

        return response()->json(['data' => ['id' => $parcel->id, 'pin' => $pin]]);
    }

    /** POST /pins/assign {parcel_ids}: the next PIN for each, in barangay, section, id order. */
    public function assignMany(Request $request): JsonResponse
    {
        Gate::authorize('assignPin', Parcel::class);
        $data = $request->validate(['parcel_ids' => ['required', 'array', 'min:1', 'max:200'], 'parcel_ids.*' => ['integer', 'distinct']]);
        $generator = $this->generator($request);

        $results = [];
        $parcels = Parcel::query()->whereKey($data['parcel_ids'])->orderBy('barangay_id')->orderBy('section')->orderBy('id')->get();
        foreach ($parcels as $parcel) {
            try {
                $results[] = ['id' => $parcel->id, 'pin' => $generator->assign($parcel), 'error' => null];
            } catch (PinUnavailable $e) {
                $results[] = ['id' => $parcel->id, 'pin' => null, 'error' => $e->getMessage()];
            }
        }

        return response()->json(['data' => $results, 'meta' => [
            'assigned' => count(array_filter($results, fn ($r) => $r['pin'] !== null)),
            'failed' => count(array_filter($results, fn ($r) => $r['pin'] === null)),
        ]]);
    }

    /** PINs of retired parcels: replaced by a split or merge (with what replaced them), or retired on their own (with why). */
    public function retired(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Parcel::class);
        $data = $request->validate(['barangay_id' => ['nullable', 'integer'], 'q' => ['nullable', 'string', 'max:40']]);

        $page = Parcel::query()->whereNotNull('retired_at')
            ->with(['barangay:id,name', 'children:parcels.id,parcels.pin'])
            ->when(isset($data['barangay_id']), fn (Builder $q) => $q->where('barangay_id', $data['barangay_id']))
            ->when(isset($data['q']), fn (Builder $q) => $q->where('pin', 'like', addcslashes((string) $data['q'], '%_\\').'%'))
            ->orderByDesc('retired_at')->orderByDesc('id')
            ->cursorPaginate(50)->withQueryString();

        return response()->json([
            'data' => collect($page->items())->map(fn (Parcel $p) => [
                'id' => $p->id,
                'pin' => $p->pin,
                'barangay' => ['id' => $p->barangay->id, 'name' => $p->barangay->name],
                'section' => $p->section,
                'area_sqm' => $p->area_sqm,
                'retired_at' => $p->retired_at?->toIso8601String(),
                'kind' => $p->children->first()?->getRelationValue('pivot')?->getAttribute('kind') ?? 'retired',
                'reason' => $p->retired_reason,
                'children' => $p->children->map(fn (Parcel $c) => ['id' => $c->id, 'pin' => $c->pin])->values(),
            ])->values(),
            'meta' => ['next_cursor' => $page->nextCursor()?->encode()],
        ]);
    }

    /** Override requests, newest first; status=pending (default), approved, rejected or all. */
    public function requests(Request $request): JsonResponse
    {
        Gate::authorize('assignPin', Parcel::class);
        $data = $request->validate(['status' => ['nullable', Rule::in([...PinRequest::STATUSES, 'all'])]]);
        $status = $data['status'] ?? 'pending';

        $rows = PinRequest::query()
            ->with(['parcel:id,pin,barangay_id,section,lot_no,retired_at', 'parcel.barangay:id,name', 'requester:id,name', 'decider:id,name'])
            ->when($status !== 'all', fn (Builder $q) => $q->where('status', $status))
            ->latest('id')->limit(200)->get();

        return response()->json(['data' => $rows->map(fn (PinRequest $r) => self::request($r))->values()]);
    }

    /**
     * POST /parcels/{parcel}/pin-requests {pin, reason}: a PIN typed by hand. An Assessor's is
     * set at once; anyone else's waits for an Assessor.
     */
    public function requestPin(Request $request, Parcel $parcel): JsonResponse
    {
        Gate::authorize('view', $parcel);
        Gate::authorize('assignPin', Parcel::class);
        abort_if($parcel->isRetired(), 422, Retirement::name($parcel).' is retired; its PIN stays retired.');
        /** @var User $user */
        $user = $request->user();
        $data = $request->validate(['pin' => ['required', 'string', 'max:40'], 'reason' => ['required', 'string', 'min:5', 'max:500']],
            ['reason.required' => 'Say why this parcel needs a PIN other than the suggested one.']);
        $pin = $this->checkPin($request, $parcel, $data['pin']);
        $suggested = $parcel->pin === null ? $this->generator($request)->suggest($parcel->loadMissing('barangay'))['pin'] : $parcel->pin;

        if (Gate::allows('overridePin', Parcel::class)) {
            $pinRequest = DB::transaction(function () use ($parcel, $pin, $suggested, $data, $user, $request) {
                $this->setPin($request, $parcel, $pin);

                return PinRequest::create([
                    'parcel_id' => $parcel->id, 'pin' => $pin, 'suggested_pin' => $suggested, 'reason' => $data['reason'],
                    'status' => 'approved', 'requested_by' => $user->id, 'decided_by' => $user->id, 'decided_at' => now(),
                    'decision_note' => 'Set by an Assessor.',
                ]);
            });

            return response()->json(['data' => self::request($pinRequest->load(['parcel.barangay', 'requester', 'decider']))], 201);
        }

        abort_if(PinRequest::where('parcel_id', $parcel->id)->where('status', 'pending')->exists(), 422,
            'A PIN request for this parcel is already waiting for an Assessor.');
        $pinRequest = PinRequest::create([
            'parcel_id' => $parcel->id, 'pin' => $pin, 'suggested_pin' => $suggested, 'reason' => $data['reason'],
            'status' => 'pending', 'requested_by' => $user->id,
        ]);

        return response()->json(['data' => self::request($pinRequest->load(['parcel.barangay', 'requester']))], 201);
    }

    public function approve(Request $request, PinRequest $pinRequest): JsonResponse
    {
        Gate::authorize('overridePin', Parcel::class);
        $data = $request->validate(['note' => ['nullable', 'string', 'max:500']]);
        abort_if($pinRequest->status !== 'pending', 422, 'This request was already '.$pinRequest->status.'.');
        $parcel = $pinRequest->parcel;
        abort_if($parcel === null || $parcel->isRetired(), 422, 'The parcel was replaced by a split or merge. Reject this request.');

        DB::transaction(function () use ($request, $pinRequest, $parcel, $data) {
            $this->setPin($request, $parcel, $this->checkPin($request, $parcel, $pinRequest->pin));
            $pinRequest->fill(['status' => 'approved', 'decided_by' => $request->user()?->id, 'decided_at' => now(), 'decision_note' => $data['note'] ?? null])->save();
        });

        return response()->json(['data' => self::request($pinRequest->refresh()->load(['parcel.barangay', 'requester', 'decider']))]);
    }

    public function reject(Request $request, PinRequest $pinRequest): JsonResponse
    {
        Gate::authorize('overridePin', Parcel::class);
        $data = $request->validate(['note' => ['required', 'string', 'min:3', 'max:500']], ['note.required' => 'Say why, so the requester can fix it.']);
        abort_if($pinRequest->status !== 'pending', 422, 'This request was already '.$pinRequest->status.'.');
        $pinRequest->fill(['status' => 'rejected', 'decided_by' => $request->user()?->id, 'decided_at' => now(), 'decision_note' => $data['note']])->save();

        return response()->json(['data' => self::request($pinRequest->refresh()->load(['parcel.barangay', 'requester', 'decider']))]);
    }

    /** The PIN in the LGU's format, unused and matching the parcel's barangay codes. */
    private function checkPin(Request $request, Parcel $parcel, string $input): string
    {
        $config = $this->config($request);
        $pin = LguConfig::formatPin($input, $config);
        if ($pin === null || ! preg_match(LguConfig::pinPattern($config), $pin)) {
            throw ValidationException::withMessages(['pin' => 'The PIN does not match your LGU\'s PIN format, e.g. '.LguConfig::pinExample($config).'.']);
        }
        if ($pin === $parcel->pin) {
            throw ValidationException::withMessages(['pin' => 'The parcel already has this PIN.']);
        }
        if (DB::table('parcels')->where('lgu_id', $parcel->lgu_id)->where('pin', $pin)->exists()) {
            throw ValidationException::withMessages(['pin' => 'Another parcel has, or had, this PIN. A PIN is never given out twice.']);
        }
        $mismatch = (new PinGenerator($config))->mismatch($parcel->loadMissing('barangay')->barangay, $pin);
        if ($mismatch !== null) {
            throw ValidationException::withMessages(['pin' => $mismatch]);
        }

        return $pin;
    }

    private function setPin(Request $request, Parcel $parcel, string $pin): void
    {
        $locked = Parcel::whereKey($parcel->id)->lockForUpdate()->firstOrFail();
        $locked->pin = $pin;
        $locked->section = LguConfig::sectionFromPin($pin, $this->config($request)) ?? $locked->section;
        $locked->save();
    }

    /** @return array<string, mixed> */
    private static function request(PinRequest $r): array
    {
        return [
            'id' => $r->id,
            'parcel' => $r->parcel ? [
                'id' => $r->parcel->id, 'pin' => $r->parcel->pin, 'section' => $r->parcel->section, 'lot_no' => $r->parcel->lot_no,
                'barangay' => $r->parcel->barangay?->name, 'retired' => $r->parcel->isRetired(),
            ] : null,
            'pin' => $r->pin,
            'suggested_pin' => $r->suggested_pin,
            'reason' => $r->reason,
            'status' => $r->status,
            'requested_by' => $r->requester?->name,
            'requested_at' => $r->created_at?->toIso8601String(),
            'decided_by' => $r->decider?->name,
            'decided_at' => $r->decided_at?->toIso8601String(),
            'decision_note' => $r->decision_note,
        ];
    }

    /** @return array<string, mixed> */
    private function config(Request $request): array
    {
        /** @var User $user */
        $user = $request->user();

        return LguConfig::resolve($user->lgu?->config);
    }

    private function generator(Request $request): PinGenerator
    {
        return new PinGenerator($this->config($request));
    }
}
