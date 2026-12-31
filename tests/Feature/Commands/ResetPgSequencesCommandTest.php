<?php

namespace Tests\Feature\Commands;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ResetPgSequencesCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_command_does_nothing_on_non_postgres_connections(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            $this->markTestSkipped('Only applies to non-Postgres connections.');
        }

        $this->artisan('app:pg-reset-sequences')
            ->expectsOutput('Not a Postgres connection; nothing to do.')
            ->assertSuccessful();
    }

    public function test_command_moves_sequences_past_imported_ids(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Requires Postgres.');
        }

        DB::table('users')->insert([
            'id' => 500,
            'name' => 'Imported',
            'email' => 'imported@example.com',
            'password' => 'x',
        ]);

        $this->artisan('app:pg-reset-sequences')->assertSuccessful();

        $next = User::factory()->create();

        $this->assertSame(501, $next->id);
    }

    public function test_command_resets_every_listed_table(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Requires Postgres.');
        }

        $this->artisan('app:pg-reset-sequences')
            ->expectsOutput('Reset users')
            ->expectsOutput('Reset roles')
            ->expectsOutput('Reset life_logs')
            ->expectsOutput('Reset life_log_categories')
            ->expectsOutput('Reset personal_access_tokens')
            ->expectsOutput('Reset failed_jobs')
            ->assertSuccessful();
    }
}
