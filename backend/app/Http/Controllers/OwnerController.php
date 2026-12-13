<?php

namespace App\Http\Controllers;

use App\Http\Resources\OwnerResource;
use App\Models\Owner;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Property owners of the signed-in user's LGU (plan Day 16). */
class OwnerController extends Controller
{
    /** Owners, optionally filtered by a name search (fuzzy, best match first). */
    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', Owner::class);
        $request->validate(['q' => ['nullable', 'string', 'max:100'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:100']]);

        $query = Owner::query()->withCount('parcels');
        $term = trim((string) $request->query('q'));
        if ($term !== '') {
            $query->search($term);
        } else {
            $query->orderBy('name');
        }

        return OwnerResource::collection($query->paginate((int) $request->query('per_page', 25))->withQueryString());
    }

    /** Likely duplicates of an owner being entered: same TIN, or a very similar name. */
    public function similar(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', Owner::class);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'tin' => ['nullable', 'string', 'max:20'],
            'except' => ['nullable', 'integer'],
        ]);

        return OwnerResource::collection(Owner::likelyDuplicates($data['name'], $this->normalizeTin($data['tin'] ?? null), $data['except'] ?? null));
    }

    public function show(Owner $owner): OwnerResource
    {
        Gate::authorize('view', $owner);

        return new OwnerResource($owner->loadCount('parcels'));
    }

    public function store(Request $request): JsonResponse
    {
        Gate::authorize('create', Owner::class);
        $owner = $this->save(new Owner, $this->validated($request));

        return $this->withDuplicates($owner)->setStatusCode(201);
    }

    public function update(Request $request, Owner $owner): JsonResponse
    {
        Gate::authorize('update', $owner);
        $this->save($owner, $this->validated($request, $owner));

        return $this->withDuplicates($owner);
    }

    public function destroy(Owner $owner): JsonResponse
    {
        Gate::authorize('delete', $owner);
        if ($owner->parcels()->exists()) {
            throw ValidationException::withMessages(['owner' => 'This owner still has parcels. Move the parcels to another owner first.']);
        }
        $owner->delete();

        return response()->json(null, 204);
    }

    /** The saved owner, with any likely duplicates as a warning (saving is not blocked). */
    private function withDuplicates(Owner $owner): JsonResponse
    {
        $duplicates = Owner::likelyDuplicates($owner->name, $owner->tin, $owner->id);

        return (new OwnerResource($owner->loadCount('parcels')))
            ->additional(['meta' => ['possible_duplicates' => OwnerResource::collection($duplicates)]])
            ->response();
    }

    /** @param array<string, mixed> $data */
    private function save(Owner $owner, array $data): Owner
    {
        try {
            $owner->fill($data)->save();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['tin' => 'Another owner already has this TIN.']);
        }

        return $owner;
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?Owner $owner = null): array
    {
        $request->merge(['tin' => $this->normalizeTin($request->input('tin'))]);
        $required = $owner ? 'sometimes' : 'required';

        return $request->validate([
            'kind' => [$required, Rule::in(Owner::KINDS)],
            'name' => [$required, 'string', 'min:2', 'max:255'],
            'tin' => ['nullable', 'regex:/^(\d{9}|\d{12})$/', Rule::unique('owners', 'tin')->where('lgu_id', $request->user()?->lgu_id)->ignore($owner?->id)],
            'address' => ['nullable', 'string', 'max:500'],
            'contact_number' => ['nullable', 'string', 'max:50'],
            'email' => ['nullable', 'email', 'max:255'],
            'remarks' => ['nullable', 'string', 'max:2000'],
        ], ['tin.regex' => 'A TIN has 9 digits, or 12 with the branch code (e.g. 123-456-789-000).']);
    }

    /** Digits only, so 123-456-789 and 123456789 are the same TIN. */
    private function normalizeTin(mixed $tin): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $tin) ?? '';

        return $digits === '' ? null : $digits;
    }
}
