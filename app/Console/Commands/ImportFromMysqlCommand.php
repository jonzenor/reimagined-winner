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

    protected $description = 'Copy users (with a role), roles, life_log_categories and life_logs from the legacy MySQL database into Postgres. The source must be a restored copy reached with a SELECT-only user, never the live database.';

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
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->error('The target connection must be pgsql; refusing to run.');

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

        foreach (self::TABLES as $table => $notNullColumn) {
            if ($this->sourceQuery($source, $table, $notNullColumn)->count() === 0) {
                $this->error("Source table {$table} has no rows to import; refusing to truncate the target.");

                return self::FAILURE;
            }
        }

        $target->transaction(function () use ($source, $target) {
            // Migrations seed default roles and categories; clear them so ids line up.
            $target->statement('TRUNCATE TABLE life_logs, users, life_log_categories, roles RESTART IDENTITY CASCADE');

            foreach (self::TABLES as $table => $notNullColumn) {
                $this->copyTable($source, $target, $table, $notNullColumn);
            }
        });

        if (Artisan::call('app:pg-reset-sequences') !== self::SUCCESS) {
            $this->error('Resetting sequences failed.');

            return self::FAILURE;
        }

        return $this->verify($source, $target);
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

    private function verify($source, $target): int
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
