<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ImportFromMysqlCommand extends Command
{
    protected $signature = 'app:import-from-mysql
        {--source=mysql_source : Name of the source database connection}
        {--force : Required when the environment is production}';

    protected $description = 'Copy users (with a role), roles, life_log_categories and life_logs from the legacy MySQL database into the target database (Postgres or MySQL). The source must be a restored copy reached with a SELECT-only user, never the live database.';

    /**
     * Tables in foreign-key order, with an optional source row filter column.
     */
    private const TABLES = [
        'roles' => null,
        'life_log_categories' => null,
        'users' => 'role_id',
        'life_logs' => null,
    ];

    public function handle(): int
    {
        $driver = DB::connection()->getDriverName();

        if (! in_array($driver, ['pgsql', 'mysql'], true)) {
            $this->error('The target connection must be pgsql or mysql; refusing to run.');

            return self::FAILURE;
        }

        if (app()->environment('production') && ! $this->option('force')) {
            $this->error('Running in production requires --force.');

            return self::FAILURE;
        }

        $sourceName = $this->option('source');
        $source = DB::connection($sourceName);
        $target = DB::connection();

        if ($source->getDriverName() !== 'mysql') {
            $this->error('The source connection must use the mysql driver; refusing to run.');

            return self::FAILURE;
        }

        if ($this->sameDatabase($source, $target)) {
            $this->error('The source and target are the same database; refusing to run.');

            return self::FAILURE;
        }

        foreach (self::TABLES as $table => $notNullColumn) {
            if ($this->sourceQuery($source, $table, $notNullColumn)->count() === 0) {
                $this->error("Source table {$table} has no rows to import; refusing to truncate the target.");

                return self::FAILURE;
            }
        }

        $target->transaction(function () use ($source, $target, $driver) {
            // Migrations seed default roles and categories; clear them so ids line up.
            if ($driver === 'pgsql') {
                $target->statement('TRUNCATE TABLE life_logs, users, life_log_categories, roles RESTART IDENTITY CASCADE');
            } else {
                // MySQL TRUNCATE commits implicitly, so use DELETE to stay inside the transaction.
                foreach (array_reverse(array_keys(self::TABLES)) as $table) {
                    $target->table($table)->delete();
                }
            }

            foreach (self::TABLES as $table => $notNullColumn) {
                $this->copyTable($source, $target, $table, $notNullColumn);
            }
        });

        if ($driver === 'pgsql') {
            if (Artisan::call('app:pg-reset-sequences') !== self::SUCCESS) {
                $this->error('Resetting sequences failed.');

                return self::FAILURE;
            }
        } else {
            // DELETE does not rewind AUTO_INCREMENT, so pin it to max(id) + 1 (DDL, after the transaction).
            foreach (array_keys(self::TABLES) as $table) {
                $next = ((int) $target->table($table)->max('id')) + 1;
                $target->statement("ALTER TABLE `{$table}` AUTO_INCREMENT = {$next}");
            }
        }

        return $this->verify($source, $target, $driver);
    }

    private function sameDatabase($source, $target): bool
    {
        if ($source->getName() === $target->getName()) {
            return true;
        }

        $a = $source->getConfig();
        $b = $target->getConfig();

        return ($a['host'] ?? null) === ($b['host'] ?? null)
            && (string) ($a['port'] ?? '') === (string) ($b['port'] ?? '')
            && ($a['database'] ?? null) === ($b['database'] ?? null);
    }

    private function sourceQuery($source, string $table, ?string $notNullColumn)
    {
        $query = $source->table($table);

        if ($notNullColumn !== null) {
            $query->whereNotNull($notNullColumn);
        }

        return $query;
    }

    private function copyTable($source, $target, string $table, ?string $notNullColumn): void
    {
        $columns = array_intersect(Schema::connection($target->getName())->getColumnListing($table), Schema::connection($source->getName())->getColumnListing($table));

        $this->sourceQuery($source, $table, $notNullColumn)
            ->select($columns)
            ->chunkById(500, function ($rows) use ($target, $table) {
                $batch = $rows->map(function ($row) use ($table) {
                    $row = (array) $row;

                    if ($table === 'users') {
                        $row['email'] = mb_strtolower($row['email']);
                    }

                    return $row;
                })->all();

                $target->table($table)->insert($batch);
            }, 'id');
    }

    private function verify($source, $target, string $driver): int
    {
        $ok = true;

        $this->line('table | source count | target count | source max(id) | target max(id)');

        foreach (self::TABLES as $table => $notNullColumn) {
            $sourceQuery = $this->sourceQuery($source, $table, $notNullColumn);
            $sourceCount = (clone $sourceQuery)->count();
            $sourceMax = (clone $sourceQuery)->max('id');
            $targetCount = $target->table($table)->count();
            $targetMax = $target->table($table)->max('id');

            $match = $sourceCount === $targetCount && (int) $sourceMax === (int) $targetMax;
            $ok = $ok && $match;

            $this->line("{$table} | {$sourceCount} | {$targetCount} | ".(int) $sourceMax.' | '.(int) $targetMax.($match ? '' : ' | MISMATCH'));
        }

        if ($driver === 'mysql') {
            $target->statement('SET SESSION information_schema_stats_expiry = 0');

            foreach (array_keys(self::TABLES) as $table) {
                $next = (int) $target->selectOne(
                    'select AUTO_INCREMENT as next_id from information_schema.TABLES where TABLE_SCHEMA = database() and TABLE_NAME = ?',
                    [$table]
                )->next_id;
                $max = (int) $target->table($table)->max('id');
                $match = $next === $max + 1;
                $ok = $ok && $match;
                $this->line("{$table} next id | {$next} | max(id)+1 = ".($max + 1).($match ? '' : ' | MISMATCH'));
            }
        }

        $sourceSum = $this->lifeLogChecksum($source);
        $targetSum = $this->lifeLogChecksum($target);
        $sumMatch = $sourceSum === $targetSum;
        $ok = $ok && $sumMatch;
        $this->line("life_logs checksum | source {$sourceSum} | target {$targetSum}".($sumMatch ? '' : ' | MISMATCH'));

        $mixed = $source->table('users')->whereNotNull('role_id')->get(['email'])
            ->filter(fn ($row) => $row->email !== mb_strtolower($row->email))->count();
        $this->line("mixed-case emails among imported users (lowercased): {$mixed}");

        if (! $ok) {
            $this->error('Verification failed.');

            return self::FAILURE;
        }

        $this->info('Import verified.');

        return self::SUCCESS;
    }

    private function lifeLogChecksum($connection): string
    {
        $lines = $connection->table('life_logs')->orderBy('id')->get(['id', 'date', 'message', 'category_id'])
            ->map(fn ($row) => $row->id.'|'.substr((string) $row->date, 0, 10).'|'.$row->message.'|'.$row->category_id);

        return md5($lines->implode("\n"));
    }
}
