<?php

use App\Enums\Role;
use App\Http\Middleware\ResolveLgu;
use App\Models\Barangay;
use App\Models\BoundaryImport;
use App\Models\Building;
use App\Models\Business;
use App\Models\Document;
use App\Models\Lgu;
use App\Models\Machinery;
use App\Models\MapScan;
use App\Models\Owner;
use App\Models\Parcel;
use App\Models\ParcelExport;
use App\Models\ParcelImport;
use App\Models\Photo;
use App\Models\PinRequest;
use App\Models\Section;
use App\Models\User;
use App\Support\Tenancy\CurrentLgu;
use App\Support\Tenancy\RowLevelSecurity;
use Database\Seeders\RolesSeeder;
use Database\Seeders\SanJuanCitySeeder;
use Illuminate\Database\QueryException;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route as Router;
use OwenIt\Auditing\Models\Audit;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/*
 * Plan Day 9: a user in LGU A can never read or write LGU B's data, at the API, Eloquent and
 * database levels. New routes and LGU-owned tables are picked up automatically.
 */

/** API routes that work without signing in. Everything else must be LGU-scoped. */
const PUBLIC_API_ROUTES = ['api/health', 'api/auth/login', 'api/auth/tokens'];

/** Query strings that list routes need, chosen to match LGU A's data if it leaked. */
const LIST_ROUTE_QUERIES = [
    'api/parcels/map' => '?bbox=114,4,127.5,22',
    'api/owners/similar' => '?name=Secret+Owner+of+A',
    'api/owners' => '?q=Secret',
    'api/parcels' => '?filter[q]=137',
    'api/search' => '?q=Secret',
];

/** Tables with an lgu_id column that row-level security does not need to cover, and why. */
const RLS_EXEMPT_TABLES = [
    'roles' => 'global role definitions (lgu_id is always null)',
    'model_has_roles' => 'role assignments, always queried for one LGU by spatie',
    'model_has_permissions' => 'direct permission assignments, always queried for one LGU by spatie',
];

beforeEach(function () {
    $this->seed([RolesSeeder::class, SanJuanCitySeeder::class]);
    $this->a = Lgu::where('psgc_code', SanJuanCitySeeder::PSGC_CODE)->sole();
    $this->b = Lgu::create(['name' => 'Municipality of Testville', 'type' => 'Municipality', 'region' => 'Region IV-A', 'psgc_code' => '0405899000']);
    $this->b->barangays()->create(['name' => 'Testville Poblacion']);

    $this->userB = User::factory()->create(['lgu_id' => $this->b->id]);
    $this->userB->setLguRole(Role::SystemAdmin);
});

afterEach(fn () => RowLevelSecurity::reset());

it('protects every non-public API route with sign-in and the LGU middleware', function () {
    $routes = collect(Router::getRoutes()->getRoutes())
        ->filter(fn (Route $r) => str_starts_with($r->uri(), 'api/'))
        ->reject(fn (Route $r) => in_array($r->uri(), PUBLIC_API_ROUTES, true));

    expect($routes)->not->toBeEmpty();
    foreach ($routes as $route) {
        $middleware = $route->gatherMiddleware();
        expect(in_array('auth:sanctum', $middleware, true))->toBeTrue("{$route->uri()} is missing auth:sanctum")
            ->and(in_array(ResolveLgu::class, $middleware, true))->toBeTrue("{$route->uri()} is missing ResolveLgu");
    }
});

it('never returns another LGU\'s data from any API list route', function () {
    $routes = collect(Router::getRoutes()->getRoutes())
        ->filter(fn (Route $r) => str_starts_with($r->uri(), 'api/') && in_array('GET', $r->methods(), true))
        ->reject(fn (Route $r) => in_array($r->uri(), PUBLIC_API_ROUTES, true) || str_contains($r->uri(), '{'));

    $owner = Owner::withoutGlobalScopes()->create(['lgu_id' => $this->a->id, 'name' => 'Secret Owner of A']);
    $parcel = foreignParcel($this->a);
    $parcel->update(['owner_id' => $owner->id]);
    $secrets = $this->a->barangays()->withoutGlobalScopes()->pluck('name')
        ->push($this->a->name, $this->a->psgc_code, $owner->name, $parcel->pin);

    foreach ($routes as $route) {
        $response = $this->actingAs($this->userB)->getJson('/'.$route->uri().(LIST_ROUTE_QUERIES[$route->uri()] ?? ''));
        if (isset(LIST_ROUTE_QUERIES[$route->uri()])) {
            // These routes must really run their search, or the check proves nothing.
            expect($response->status())->toBe(200, "GET /{$route->uri()} returned {$response->status()}");
        }
        $body = $response->getContent();
        if ($body === false && $response->baseResponse instanceof BinaryFileResponse) {
            // A download, such as the inventory workbook: its text, unzipped if need be.
            $file = $response->baseResponse->getFile()->getPathname();
            $zip = new ZipArchive;
            $body = $zip->open($file) === true ? (string) $zip->getFromName('xl/sharedStrings.xml') : (string) file_get_contents($file);
        }
        foreach ($secrets as $secret) {
            expect($body)->not->toContain($secret, "GET /{$route->uri()} leaked \"{$secret}\"");
        }
    }
});

/** One parcel of LGU A, with a PIN in the default format. */
function foreignParcel(Lgu $a): Parcel
{
    return once(fn () => Parcel::factory()->create([
        'lgu_id' => $a->id,
        'barangay_id' => Barangay::withoutGlobalScopes()->where('lgu_id', $a->id)->value('id'),
        'pin' => '137-14-001-01-001',
    ]));
}

/** For each route parameter, a record of LGU A that LGU B must never reach. */
function foreignRecord(string $parameter, Lgu $a): int|string|null
{
    return match ($parameter) {
        'barangay' => Barangay::withoutGlobalScopes()->where('lgu_id', $a->id)->value('id'),
        'user' => User::factory()->create(['lgu_id' => $a->id])->id,
        'owner' => Owner::withoutGlobalScopes()->create(['lgu_id' => $a->id, 'name' => 'Owner of A'])->id,
        'parcel' => foreignParcel($a)->id,
        'pin' => foreignParcel($a)->pin,
        'boundaryImport' => BoundaryImport::withoutGlobalScopes()->create([
            'lgu_id' => $a->id, 'original_name' => 'a.geojson', 'path' => 'x', 'status' => BoundaryImport::READY,
        ])->id,
        'section' => Section::withoutGlobalScopes()->firstOrCreate(
            ['barangay_id' => Barangay::withoutGlobalScopes()->where('lgu_id', $a->id)->value('id'), 'number' => 1],
            ['lgu_id' => $a->id],
        )->id,
        'pinRequest' => PinRequest::withoutGlobalScopes()->firstOrCreate(
            ['parcel_id' => foreignParcel($a)->id, 'status' => 'pending'],
            ['lgu_id' => $a->id, 'pin' => '137-14-001-01-999', 'reason' => 'Test'],
        )->id,
        'mapScan' => MapScan::withoutGlobalScopes()->firstOrCreate(
            ['lgu_id' => $a->id, 'name' => 'Scan of A'],
            ['original_name' => 'a.tif', 'path' => 'lgus/test/scans/a.tif', 'status' => 'ready'],
        )->id,
        'parcelExport' => ParcelExport::withoutGlobalScopes()->firstOrCreate(
            ['lgu_id' => $a->id, 'format' => 'csv'],
            ['user_id' => User::factory()->create(['lgu_id' => $a->id])->id, 'status' => 'ready'],
        )->id,
        'parcelImport' => ParcelImport::withoutGlobalScopes()->firstOrCreate(
            ['lgu_id' => $a->id, 'path' => 'lgus/test/imports/a.geojson'],
            ['kind' => 'parcels', 'format' => 'geojson', 'original_name' => 'a.geojson', 'status' => 'validated'],
        )->id,
        'building' => Building::withoutGlobalScopes()->firstOrCreate(
            ['lgu_id' => $a->id, 'parcel_id' => foreignParcel($a)->id, 'kind' => 'residential'],
        )->id,
        'photo' => Photo::withoutGlobalScopes()->firstOrCreate(
            ['lgu_id' => $a->id, 'photoable_type' => 'parcel', 'photoable_id' => foreignParcel($a)->id],
            ['path' => 'lgus/test/photos/a.jpg', 'original_name' => 'a.jpg', 'mime' => 'image/jpeg', 'size' => 1, 'status' => 'ready'],
        )->id,
        'machinery' => Machinery::withoutGlobalScopes()->firstOrCreate(
            ['lgu_id' => $a->id, 'parcel_id' => foreignParcel($a)->id, 'name' => 'Generator of A'],
            ['kind' => 'power', 'acquisition_cost' => 1000],
        )->id,
        'business' => Business::withoutGlobalScopes()->firstOrCreate(
            ['lgu_id' => $a->id, 'name' => 'Secret Store of A'],
            ['kind' => 'retail', 'parcel_id' => foreignParcel($a)->id],
        )->id,
        'document' => Document::withoutGlobalScopes()->firstOrCreate(
            ['lgu_id' => $a->id, 'parcel_id' => foreignParcel($a)->id, 'title' => 'Title of A'],
            ['kind' => 'title', 'path' => 'lgus/test/documents/a.pdf', 'original_name' => 'a.pdf', 'mime' => 'application/pdf', 'size' => 1],
        )->id,
        // Another LGU's integration key: its number is found, and refused.
        'key' => User::factory()->create(['lgu_id' => $a->id])->createToken('BPLS', ['bpls:sync'])->accessToken->id,
        // Tile coordinates of a scan's tile: not records, any number does.
        'z', 'x', 'y' => 18,
        default => null,
    };
}

it('never lets another LGU read or change a record by its id', function () {
    $routes = collect(Router::getRoutes()->getRoutes())
        ->filter(fn (Route $r) => str_starts_with($r->uri(), 'api/') && str_contains($r->uri(), '{'));

    expect($routes)->not->toBeEmpty();
    foreach ($routes as $route) {
        // Parcel vector tiles are addressed by map position, not by a record: they always show
        // the user's own LGU (tested in ParcelTileTest).
        if (array_diff($route->parameterNames(), ['z', 'x', 'y']) === []) {
            continue;
        }
        $uri = $route->uri();
        foreach ($route->parameterNames() as $name) {
            $id = foreignRecord($name, $this->a);
            expect($id)->not->toBeNull("Add a foreign record for {{$name}} in foreignRecord()");
            $uri = str_replace('{'.$name.'}', (string) $id, $uri);
        }
        foreach (array_diff($route->methods(), ['HEAD']) as $method) {
            $status = $this->actingAs($this->userB)->json($method, '/'.$uri, ['name' => 'Hijacked'])->status();
            expect($status)->toBeIn([403, 404], "{$method} /{$uri} returned {$status}");
        }
    }
    expect(Barangay::withoutGlobalScopes()->where('name', 'Hijacked')->exists())->toBeFalse();
});

it('enables row-level security on every LGU-owned table', function () {
    $tables = collect(DB::select(<<<'SQL'
        SELECT c.relname AS table, c.relrowsecurity AS rls
        FROM pg_class c
        JOIN pg_namespace n ON n.oid = c.relnamespace AND n.nspname = 'public'
        WHERE c.relkind = 'r'
          AND (c.relname = 'lgus' OR EXISTS (
              SELECT 1 FROM information_schema.columns col
              WHERE col.table_schema = 'public' AND col.table_name = c.relname AND col.column_name = 'lgu_id'))
        SQL));

    expect($tables->pluck('table'))->toContain('barangays', 'users', 'audits', 'lgus');
    foreach ($tables as $t) {
        if (array_key_exists($t->table, RLS_EXEMPT_TABLES)) {
            continue;
        }
        expect($t->rls)->toBeTrue("{$t->table} has lgu_id but no row-level security");
    }
});

it('hides other LGUs\' rows in the database even without a where clause', function () {
    RowLevelSecurity::actAs($this->b->id, bypass: false);

    expect(DB::table('barangays')->pluck('name')->all())->toBe(['Testville Poblacion'])
        ->and(DB::table('lgus')->pluck('id')->all())->toBe([$this->b->id])
        ->and(DB::table('users')->pluck('lgu_id')->unique()->all())->toBe([$this->b->id]);
});

it('refuses to write a row into another LGU', function () {
    RowLevelSecurity::actAs($this->b->id, bypass: false);

    // A savepoint, so the expected error does not abort the test's transaction.
    expect(fn () => DB::transaction(fn () => DB::table('barangays')->insert(
        ['lgu_id' => $this->a->id, 'name' => 'Sneaky', 'created_at' => now(), 'updated_at' => now()],
    )))->toThrow(QueryException::class, 'row-level security');
});

it('cannot change another LGU\'s rows', function () {
    RowLevelSecurity::actAs($this->b->id, bypass: false);

    expect(DB::table('barangays')->where('lgu_id', $this->a->id)->update(['name' => 'Renamed']))->toBe(0);
    RowLevelSecurity::reset();
    expect(Barangay::withoutGlobalScopes()->where('name', 'Renamed')->exists())->toBeFalse();
});

it('lets the super admin see every LGU', function () {
    RowLevelSecurity::actAs(null, bypass: true);

    expect(DB::table('lgus')->count())->toBe(2)
        ->and(DB::table('barangays')->count())->toBe(22);
});

it('scopes Eloquent queries and new rows to the current LGU', function () {
    app(CurrentLgu::class)->set($this->b);

    expect(Barangay::pluck('name')->all())->toBe(['Testville Poblacion']);
    expect(Barangay::create(['name' => 'New One'])->lgu_id)->toBe($this->b->id);

    app(CurrentLgu::class)->clear();
});

it('records changes in the audit log, tagged with the LGU', function () {
    config(['audit.console' => true]);
    $this->actingAs($this->userB);
    app(CurrentLgu::class)->set($this->b);

    $barangay = Barangay::where('name', 'Testville Poblacion')->sole();
    $barangay->update(['name' => 'Testville Centro']);

    $audit = Audit::where('auditable_type', Barangay::class)->where('event', 'updated')->sole();
    expect($audit->lgu_id)->toBe($this->b->id)
        ->and($audit->user_id)->toBe($this->userB->id)
        ->and($audit->old_values)->toBe(['name' => 'Testville Poblacion'])
        ->and($audit->new_values)->toBe(['name' => 'Testville Centro']);

    app(CurrentLgu::class)->clear();
});

it('keeps each LGU\'s audit trail private and append-only', function () {
    config(['audit.console' => true]);
    app(CurrentLgu::class)->set($this->a);
    $this->a->barangays()->first()->update(['name' => 'Changed in A']);
    app(CurrentLgu::class)->clear();

    RowLevelSecurity::actAs($this->b->id, bypass: false);
    expect(DB::table('audits')->where('lgu_id', $this->a->id)->count())->toBe(0);

    RowLevelSecurity::actAs($this->a->id, bypass: false);
    expect(DB::table('audits')->count())->toBeGreaterThan(0);
    expect(fn () => DB::transaction(fn () => DB::table('audits')->delete()))->toThrow(QueryException::class, 'permission denied');
});
