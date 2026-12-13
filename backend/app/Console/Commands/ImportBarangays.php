<?php

namespace App\Console\Commands;

use App\Domain\Barangays\PsgcBarangayFile;
use App\Models\Barangay;
use App\Models\Lgu;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Imports an LGU's barangay list from a PSA PSGC CSV (plan Day 13). Existing barangays are
 * matched by 10-digit code, then 9-digit code, then name, and updated; new ones are added.
 * Nothing is deleted: barangays missing from the file are only reported.
 */
class ImportBarangays extends Command
{
    protected $signature = 'barangays:import
        {lgu : The LGU\'s 10-digit PSGC code or its id}
        {file : Path to the PSGC CSV (PSA publication saved as CSV)}
        {--dry-run : Show what would change without saving}';

    protected $description = 'Import or update an LGU\'s barangays from a PSA PSGC CSV file';

    public function handle(): int
    {
        $lgu = Lgu::where('psgc_code', $this->argument('lgu'))->first()
            ?? (ctype_digit((string) $this->argument('lgu')) ? Lgu::find((int) $this->argument('lgu')) : null);
        if (! $lgu) {
            $this->error('No LGU with that PSGC code or id.');

            return self::FAILURE;
        }

        try {
            $all = PsgcBarangayFile::read((string) $this->argument('file'));
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        // Keep only this LGU's barangays: codes share the LGU's region-province-city prefix.
        $prefix10 = substr($lgu->psgc_code, 0, $lgu->type === 'Province' ? 5 : 7);
        $prefix9 = $lgu->correspondence_code ? substr($lgu->correspondence_code, 0, $lgu->type === 'Province' ? 4 : 6) : null;
        $rows = array_values(array_filter($all, fn ($r) => ($r['psgc_code'] && str_starts_with($r['psgc_code'], $prefix10))
            || ($prefix9 && $r['correspondence_code'] && str_starts_with($r['correspondence_code'], $prefix9))));

        if ($rows === []) {
            $this->error("The file has no barangays for {$lgu->name} (codes starting {$prefix10}).");

            return self::FAILURE;
        }

        $existing = Barangay::withoutGlobalScopes()->where('lgu_id', $lgu->id)->get();
        $seen = [];
        $counts = ['created' => 0, 'updated' => 0, 'unchanged' => 0];
        $report = [];

        DB::transaction(function () use ($rows, $existing, $lgu, &$seen, &$counts, &$report) {
            foreach ($rows as $row) {
                $match = $existing->first(fn ($b) => $row['psgc_code'] && $b->psgc_code === $row['psgc_code'])
                    ?? $existing->first(fn ($b) => $row['correspondence_code'] && $b->correspondence_code === $row['correspondence_code'])
                    ?? $existing->first(fn ($b) => PsgcBarangayFile::normalizeName($b->name) === PsgcBarangayFile::normalizeName($row['name']));

                $values = array_filter([
                    'psgc_code' => $row['psgc_code'],
                    'correspondence_code' => $row['correspondence_code'],
                ]);

                if ($match) {
                    $seen[] = $match->id;
                    $match->fill($values);
                    if ($match->isDirty()) {
                        $report[] = ['updated', $match->name, implode(', ', array_keys($match->getDirty()))];
                        $counts['updated']++;
                        if (! $this->option('dry-run')) {
                            $match->save();
                        }
                    } else {
                        $counts['unchanged']++;
                    }

                    continue;
                }

                $report[] = ['new', $row['name'], $row['psgc_code'] ?? $row['correspondence_code']];
                $counts['created']++;
                if (! $this->option('dry-run')) {
                    Barangay::withoutGlobalScopes()->create(['lgu_id' => $lgu->id, 'name' => $row['name'], ...$values]);
                }
            }
        });

        if ($report !== []) {
            $this->table(['Change', 'Barangay', 'Detail'], $report);
        }
        $missing = $existing->whereNotIn('id', $seen)->pluck('name');
        $prefix = $this->option('dry-run') ? '[dry run] would have ' : '';
        $this->info("{$lgu->name}: {$prefix}created {$counts['created']}, updated {$counts['updated']}, unchanged {$counts['unchanged']}.");
        if ($missing->isNotEmpty()) {
            $this->warn('In eTaxMap but not in the file (left as is): '.$missing->implode(', '));
        }

        return self::SUCCESS;
    }
}
