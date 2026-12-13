<?php

namespace App\Http\Controllers;

use App\Domain\Lgus\LguConfig;
use App\Models\Barangay;
use App\Models\Owner;
use App\Models\Parcel;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use OwenIt\Auditing\Models\Audit;

/**
 * A parcel's change history (plan Day 26): who changed what and when, newest first, from the
 * audit log. Values are shown as people know them (owner and barangay names, class names,
 * status labels), not as ids. IP addresses and browsers stay in the audit log for
 * administrators; tax status changes are shown only to those who may see tax status.
 */
class ParcelHistoryController extends Controller
{
    private const LABELS = [
        'pin' => 'PIN',
        'barangay_id' => 'Barangay',
        'section' => 'Section',
        'lot_no' => 'Lot no.',
        'block_no' => 'Block no.',
        'survey_no' => 'Survey no.',
        'title_no' => 'Title no.',
        'owner_id' => 'Declared owner',
        'classification' => 'Classification',
        'titled_area_sqm' => 'Titled area',
        'assessment_status' => 'Assessment status',
        'tax_status' => 'Tax status',
        'geometry' => 'Shape',
        'remarks' => 'Remarks',
    ];

    private const STATUS_LABELS = [
        'draft' => 'Draft', 'unassessed' => 'Unassessed', 'for_appraisal' => 'For appraisal', 'assessed' => 'Assessed',
        'paid' => 'Paid', 'unpaid' => 'Unpaid', 'delinquent' => 'Delinquent',
    ];

    public function __invoke(Request $request, Parcel $parcel): JsonResponse
    {
        Gate::authorize('view', $parcel);
        $request->validate(['per_page' => ['nullable', 'integer', 'min:1', 'max:100']]);
        $withTax = Gate::allows('viewTaxStatus', Parcel::class);

        $page = Audit::query()
            ->where('auditable_type', $parcel->getMorphClass())
            ->where('auditable_id', $parcel->getKey())
            ->with('user')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->cursorPaginate((int) $request->query('per_page', 25));

        /** @var Collection<int, Audit> $audits */
        $audits = collect($page->items());
        $names = $this->names($audits);
        /** @var User $user */
        $user = $request->user();
        /** @var list<array{code: string, name: string}> $configured */
        $configured = LguConfig::resolve($user->lgu?->config)['classifications'];
        /** @var Collection<string, string> $classes */
        $classes = collect(array_column($configured, 'name', 'code'));

        $entries = $audits->map(function (Audit $audit) use ($names, $classes, $withTax) {
            $old = (array) $audit->old_values;
            $new = (array) $audit->new_values;
            $fields = array_values(array_filter(
                array_unique([...array_keys($new), ...array_keys($old)]),
                fn (string $f) => isset(self::LABELS[$f]) && ($withTax || $f !== 'tax_status'),
            ));
            $show = fn (string $field, mixed $value) => $this->display($field, $value, $names, $classes);
            $actor = $audit->getRelationValue('user');

            return [
                'id' => $audit->getKey(),
                'event' => $audit->getAttribute('event'),
                'at' => $audit->getAttribute('created_at')?->toIso8601String(),
                'user' => $actor instanceof User ? ['id' => $actor->id, 'name' => $actor->name] : null,
                'changes' => array_map(fn (string $f) => [
                    'field' => $f,
                    'label' => self::LABELS[$f],
                    'old' => $audit->getAttribute('event') === 'created' ? null : $show($f, $old[$f] ?? null),
                    'new' => $show($f, $new[$f] ?? null),
                ], $fields),
            ];
        })
            // An edit that only touched hidden fields (tax status, for most people) is left out.
            ->filter(fn (array $e) => $e['event'] !== 'updated' || $e['changes'] !== [])
            ->values();

        return response()->json([
            'data' => $entries,
            'meta' => ['next_cursor' => $page->nextCursor()?->encode()],
        ]);
    }

    /**
     * Owner and barangay names for the ids in these audits, in two queries.
     *
     * @param  Collection<int, Audit>  $audits
     * @return array{owner_id: Collection<int, string>, barangay_id: Collection<int, string>}
     */
    private function names(Collection $audits): array
    {
        $ids = fn (string $field) => $audits
            ->flatMap(fn (Audit $a) => [((array) $a->old_values)[$field] ?? null, ((array) $a->new_values)[$field] ?? null])
            ->filter()->unique()->values();

        return [
            'owner_id' => Owner::whereIn('id', $ids('owner_id'))->pluck('name', 'id'),
            'barangay_id' => Barangay::whereIn('id', $ids('barangay_id'))->pluck('name', 'id'),
        ];
    }

    /**
     * @param  array{owner_id: Collection<int, string>, barangay_id: Collection<int, string>}  $names
     * @param  Collection<string, string>  $classes
     */
    private function display(string $field, mixed $value, array $names, Collection $classes): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return match ($field) {
            'owner_id', 'barangay_id' => $names[$field]->get((int) $value) ?? "#{$value} (deleted)",
            'classification' => ($classes->get((string) $value) ?? $value)." ({$value})",
            'assessment_status', 'tax_status' => self::STATUS_LABELS[$value] ?? (string) $value,
            'titled_area_sqm' => number_format((float) $value, 2).' m²',
            default => is_scalar($value) ? (string) $value : (string) json_encode($value),
        };
    }
}
