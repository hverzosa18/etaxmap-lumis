<?php

namespace App\Console\Commands;

use App\Domain\Parcels\FakeParcelGenerator;
use App\Enums\Role;
use App\Models\Lgu;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Load test data (plan Day 52): a fake LGU of its own with 100,000 fake parcels and fake Tax
 * Mappers whose API tokens k6 uses (one per simulated user, as the API rate limit is per
 * user), so real LGUs' data is never touched. The tokens and the test area are written to
 * storage/app/private/loadtest/ (git-ignored) for the k6 container, and never printed. The
 * tokens only reach the fake LGU and expire after two days. Development and testing only.
 */
class PrepareLoadTest extends Command
{
    public const PSGC = '9999900000';

    public const USERNAME = 'loadtest.mapper';

    protected $signature = 'loadtest:prepare
        {--count=100000 : How many fake parcels}
        {--users=100 : How many fake users (k6 virtual users) get a token}
        {--remove : Remove the load test LGU, its parcels, user and token}';

    protected $description = 'Create a fake LGU with fake parcels and an API token for the k6 load test';

    public function handle(): int
    {
        if (app()->isProduction()) {
            $this->error('Load test data is for development and testing only.');

            return self::FAILURE;
        }
        $dir = storage_path('app/private/loadtest');

        if ($this->option('remove')) {
            $lgu = Lgu::where('psgc_code', self::PSGC)->first();
            if ($lgu) {
                FakeParcelGenerator::removeFrom($lgu);
                User::where('lgu_id', $lgu->id)->each(function (User $user) {
                    $user->tokens()->delete();
                    $user->delete();
                });
                $lgu->delete();
            }
            File::deleteDirectory($dir);
            $this->info('Removed the load test LGU, its parcels, users and tokens.');

            return self::SUCCESS;
        }

        $lgu = Lgu::firstOrCreate(['psgc_code' => self::PSGC], [
            'name' => 'Load Test City (fake data)',
            'type' => 'City',
            'region' => 'NCR',
        ]);
        $userCount = max(1, min(500, (int) $this->option('users')));
        $users = [];
        $password = Hash::make(Str::random(48)); // nobody signs in with these: k6 uses API tokens
        for ($i = 1; $i <= $userCount; $i++) {
            $n = sprintf('%03d', $i);
            $user = User::firstOrCreate(['username' => self::USERNAME.$n], [
                'lgu_id' => $lgu->id,
                'name' => "Load Test Mapper {$n} (fake)",
                'email' => "loadtest.mapper{$n}@example.test",
                'password' => $password,
            ]);
            $user->setLguRole(Role::TaxMapper);
            $users[] = $user;
        }

        $count = max(1, min(100000, (int) $this->option('count')));
        $started = microtime(true);
        $result = FakeParcelGenerator::run($lgu, $count);
        $this->info(sprintf('Created %s parcels in %.1f s.', number_format($result['parcels']), microtime(true) - $started));
        DB::statement('analyze parcels');

        $extent = DB::selectOne(
            'select ST_XMin(e) as w, ST_YMin(e) as s, ST_XMax(e) as e, ST_YMax(e) as n, min_id, max_id
             from (select ST_Extent(geom)::geometry as e, min(id) as min_id, max(id) as max_id from parcels where lgu_id = ?) x',
            [$lgu->id],
        );
        $pins = DB::table('parcels')->where('lgu_id', $lgu->id)->whereNotNull('pin')->inRandomOrder()->limit(200)->pluck('pin');
        $names = DB::table('owners')->where('lgu_id', $lgu->id)->inRandomOrder()->limit(200)->pluck('name')
            ->map(fn ($n) => Str::of($n)->explode(' ')->last());

        $tokens = array_map(function (User $user) {
            $user->tokens()->delete();

            return $user->createToken('k6 load test', ['*'], now()->addDays(2))->plainTextToken;
        }, $users);

        // Readable by the k6 container's own user; the folder is git-ignored.
        File::ensureDirectoryExists($dir, 0755);
        File::put("{$dir}/tokens.txt", implode("\n", $tokens)."\n");
        chmod("{$dir}/tokens.txt", 0644);
        File::put("{$dir}/area.json", (string) json_encode([
            'bbox' => [(float) $extent->w, (float) $extent->s, (float) $extent->e, (float) $extent->n],
            'ids' => [(int) $extent->min_id, (int) $extent->max_id],
            'pins' => $pins->values(),
            'names' => $names->unique()->values(),
        ], JSON_PRETTY_PRINT));
        chmod("{$dir}/area.json", 0644);

        $this->line(sprintf('%d tokens and the test area are in storage/app/private/loadtest/ (valid 2 days). See loadtest/README.md.', count($tokens)));

        return self::SUCCESS;
    }
}
