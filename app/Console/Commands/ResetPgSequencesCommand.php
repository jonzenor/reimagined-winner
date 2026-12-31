<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ResetPgSequencesCommand extends Command
{
    protected $signature = 'app:pg-reset-sequences';

    protected $description = 'Set every table id sequence to max(id) (Postgres only; run after importing rows with explicit ids).';

    public function handle(): int
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->info('Not a Postgres connection; nothing to do.');

            return self::SUCCESS;
        }

        $names = collect(Schema::getTables())->pluck('name')->sort()->values();

        foreach ($names as $name) {

            if (! Schema::hasColumn($name, 'id')) {
                continue;
            }

            $sequence = DB::selectOne('select pg_get_serial_sequence(?, ?) as seq', [$name, 'id'])->seq;

            if ($sequence === null) {
                continue;
            }

            // An empty table is set to 1 with is_called = false so the next id is 1.
            DB::statement(
                'select setval(?, coalesce((select max(id) from "'.str_replace('"', '""', $name).'"), 1), (select max(id) is not null from "'.str_replace('"', '""', $name).'"))',
                [$sequence]
            );

            $this->line("Reset {$name}");
        }

        return self::SUCCESS;
    }
}
