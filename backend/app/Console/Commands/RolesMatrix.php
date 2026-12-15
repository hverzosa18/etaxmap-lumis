<?php

namespace App\Console\Commands;

use App\Enums\Permission;
use App\Enums\Role;
use Illuminate\Console\Command;

/** Prints the role × permission matrix as a Markdown table, for docs/roles.md (plan Day 74). */
class RolesMatrix extends Command
{
    protected $signature = 'roles:matrix';

    protected $description = 'Print the role and permission matrix as a Markdown table';

    public function handle(): int
    {
        $this->line(self::markdown());

        return self::SUCCESS;
    }

    public static function markdown(): string
    {
        $roles = Role::cases();
        $lines = [
            '| Can … | '.implode(' | ', array_map(fn (Role $r) => $r->label(), $roles)).' |',
            '|---|'.str_repeat(':-:|', count($roles)),
        ];
        foreach (Permission::cases() as $permission) {
            $holders = Permission::matrix()[$permission->value];
            $lines[] = '| '.$permission->label().' | '.implode(' | ', array_map(fn (Role $r) => in_array($r, $holders, true) ? '✓' : '', $roles)).' |';
        }

        return implode("\n", $lines);
    }
}
