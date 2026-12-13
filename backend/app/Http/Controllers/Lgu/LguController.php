<?php

namespace App\Http\Controllers\Lgu;

use App\Domain\Lgus\LguConfig;
use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateLguConfigRequest;
use App\Models\Lgu;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The signed-in user's own LGU: profile, configuration (plan Day 11) and logo (Day 12).
 * Name, type, region, province and PSGC code are set by platform admins in /admin.
 */
class LguController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $lgu = $this->lgu($request);
        Gate::authorize('view', $lgu);

        return response()->json(['data' => self::present($lgu)]);
    }

    public function update(Request $request): JsonResponse
    {
        $lgu = $this->lgu($request);
        Gate::authorize('update', $lgu);

        $lgu->update($request->validate([
            'office_name' => ['nullable', 'string', 'max:255'],
            'income_class' => ['nullable', 'string', 'max:20'],
        ]));

        return response()->json(['data' => self::present($lgu)]);
    }

    public function updateConfig(UpdateLguConfigRequest $request): JsonResponse
    {
        $lgu = $this->lgu($request);
        $lgu->update(['config' => $request->validated('config')]);

        return response()->json(['data' => self::present($lgu)]);
    }

    public function uploadLogo(Request $request): JsonResponse
    {
        $lgu = $this->lgu($request);
        Gate::authorize('update', $lgu);
        $request->validate(['logo' => ['required', 'image', 'mimes:png,jpg,jpeg', 'max:2048', 'dimensions:min_width=64,min_height=64,max_width=4000,max_height=4000']]);

        $old = $lgu->logo_path;
        $file = $request->file('logo');
        $path = $file->storeAs("lgus/{$lgu->id}", 'logo-'.Str::uuid().'.'.$file->extension(), 's3');
        abort_if($path === false, 500, 'The logo could not be stored.');

        $lgu->update(['logo_path' => $path]);
        if ($old) {
            Storage::disk('s3')->delete($old);
        }

        return response()->json(['data' => self::present($lgu)]);
    }

    public function deleteLogo(Request $request): JsonResponse
    {
        $lgu = $this->lgu($request);
        Gate::authorize('update', $lgu);

        if ($lgu->logo_path) {
            Storage::disk('s3')->delete($lgu->logo_path);
            $lgu->update(['logo_path' => null]);
        }

        return response()->json(['data' => self::present($lgu)]);
    }

    /** Streams the logo, so the browser never needs direct access to object storage. */
    public function logo(Request $request): StreamedResponse
    {
        $lgu = $this->lgu($request);
        Gate::authorize('view', $lgu);
        abort_unless($lgu->logo_path && Storage::disk('s3')->exists($lgu->logo_path), 404);

        return Storage::disk('s3')->response($lgu->logo_path, null, [
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }

    /** @return array<string, mixed> */
    public static function present(Lgu $lgu): array
    {
        return [
            'id' => $lgu->id,
            'name' => $lgu->name,
            'type' => $lgu->type,
            'province' => $lgu->province,
            'region' => $lgu->region,
            'psgc_code' => $lgu->psgc_code,
            'correspondence_code' => $lgu->correspondence_code,
            'income_class' => $lgu->income_class,
            'office_name' => $lgu->office_name,
            'logo_url' => $lgu->logoUrl(),
            'config' => LguConfig::resolve($lgu->config),
        ];
    }

    private function lgu(Request $request): Lgu
    {
        /** @var User $user */
        $user = $request->user();
        abort_if($user->lgu === null, 404, 'This account is not tied to an LGU.');

        return $user->lgu;
    }
}
