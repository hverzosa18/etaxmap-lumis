<?php

namespace App\Http\Controllers;

use App\Enums\Permission;
use App\Models\Building;
use App\Models\Business;
use App\Models\Document;
use App\Models\Machinery;
use App\Models\Owner;
use App\Models\Parcel;
use App\Models\Photo;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use OwenIt\Auditing\Models\Audit;

/**
 * The home dashboard (plan Day 73): LGU-wide counts, data quality checks and, for those who may
 * read the audit log, recent changes. The per-barangay inventory is on GET /barangays.
 */
class DashboardController extends Controller
{
    private const RECORDS = [
        Parcel::class => 'parcel', Owner::class => 'owner', Building::class => 'building', Machinery::class => 'machine',
        Business::class => 'business', Document::class => 'document', Photo::class => 'photo', User::class => 'user',
    ];

    private const EVENTS = ['created' => 'added', 'updated' => 'changed', 'deleted' => 'removed', 'restored' => 'restored'];

    public function __invoke(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->lgu_id !== null && $user->can(Permission::ViewParcels->value), 403);
        $lgu = (int) $user->lgu_id;

        $parcels = DB::selectOne(
            "select count(*) filter (where retired_at is null) as active, count(*) filter (where retired_at is null and geom is not null) as mapped,
                    count(*) filter (where retired_at is null and pin is null) as without_pin, count(*) filter (where retired_at is not null) as retired,
                    count(*) filter (where retired_at is null and assessment_status = 'assessed') as assessed
             from parcels where lgu_id = ?", [$lgu]);
        $businesses = DB::selectOne(
            "select count(*) filter (where permit_status <> 'closed') as open, count(*) filter (where permit_status <> 'closed' and parcel_id is not null) as linked
             from businesses where lgu_id = ?", [$lgu]);

        // Checking every parcel's overlaps takes a moment: kept for ten minutes.
        $quality = Cache::remember("dashboard-quality:{$lgu}", now()->addMinutes(10), function () use ($lgu) {
            $row = DB::selectOne('select * from app_lgu_quality(?)', [$lgu]);

            return [
                'overlaps' => (int) ($row->overlaps ?? 0),
                'area_mismatch' => (int) ($row->area_mismatch ?? 0),
                'duplicate_owners' => (int) ($row->duplicate_owners ?? 0),
                'checked_at' => now()->toIso8601String(),
            ];
        });

        return response()->json(['data' => [
            'parcels' => array_map('intval', (array) $parcels),
            'owners' => Owner::count(),
            'buildings' => Building::whereHas('parcel', fn ($q) => $q->whereNull('retired_at'))->count(),
            'machinery' => Machinery::where('status', '<>', 'dismantled')->count(),
            'businesses' => array_map('intval', (array) $businesses),
            'documents' => Document::count(),
            'quality' => $quality,
            'activity' => $user->can(Permission::ViewAuditLog->value) ? $this->activity() : null,
        ]]);
    }

    /** @return list<array<string, mixed>> */
    private function activity(): array
    {
        $audits = Audit::query()->with('user')
            ->whereIn('auditable_type', array_map(fn (string $c) => (new $c)->getMorphClass(), array_keys(self::RECORDS)))
            ->orderByDesc('created_at')->orderByDesc('id')->limit(12)->get();
        $pins = Parcel::whereIn('id', $audits->where('auditable_type', (new Parcel)->getMorphClass())->pluck('auditable_id'))->pluck('pin', 'id');

        return $audits->map(function (Audit $a) use ($pins) {
            $class = collect(self::RECORDS)->keys()->first(fn (string $c) => (new $c)->getMorphClass() === $a->auditable_type);
            $thing = $class ? self::RECORDS[$class] : 'record';
            $new = (array) $a->new_values;
            $old = (array) $a->old_values;
            $name = $new['name'] ?? $old['name'] ?? $new['label'] ?? $old['label'] ?? $new['title'] ?? $old['title'] ?? null;
            if ($thing === 'parcel') {
                $name = $pins[$a->auditable_id] ?? null;
            }
            $actor = $a->getRelationValue('user');

            return [
                'id' => $a->id,
                'what' => ucfirst(self::EVENTS[$a->event] ?? $a->event).' '.$thing.($name ? " {$name}" : " #{$a->auditable_id}"),
                'fields' => $a->event === 'updated' ? count($new) : null,
                'who' => $actor instanceof User ? $actor->name : 'System',
                'when' => $a->created_at?->toIso8601String(),
                'parcel_id' => $thing === 'parcel' ? (int) $a->auditable_id : null,
            ];
        })->values()->all();
    }
}
