<?php

namespace Tests\Feature\Commands;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ImportFromMysqlCommandTest extends TestCase
{
    use DatabaseMigrations; // ALTER TABLE on MySQL commits implicitly, so a wrapping transaction is not safe.

    private function isPgsql(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['pgsql', 'mysql'], true);
    }

    private function seedSource(bool $empty = false): void
    {
        if (! env('SOURCE_DB_DATABASE')) {
            $this->markTestSkipped('Requires a scratch MySQL source (SOURCE_DB_* variables).');
        }

        $c = DB::connection('mysql_source');
        $s = Schema::connection('mysql_source');
        $s->disableForeignKeyConstraints();
        foreach (['life_logs', 'users', 'life_log_categories', 'roles'] as $table) {
            $s->dropIfExists($table);
        }

        $s->create('roles', function ($t) {
            $t->id();
            $t->text('name');
            $t->text('color');
            $t->timestamps();
        });
        $s->create('life_log_categories', function ($t) {
            $t->id();
            $t->text('name');
            $t->text('icon');
            $t->text('color');
            $t->timestamps();
        });
        $s->create('users', function ($t) {
            $t->id();
            $t->string('name');
            $t->string('email');
            $t->timestamp('email_verified_at')->nullable();
            $t->string('password');
            $t->rememberToken();
            $t->timestamps();
            $t->integer('role_id')->nullable();
        });
        $s->create('life_logs', function ($t) {
            $t->id();
            $t->date('date');
            $t->text('message');
            $t->bigInteger('category_id');
            $t->timestamps();
        });

        if ($empty) {
            return;
        }

        $ts = '2023-01-02 03:04:05';
        $c->table('roles')->insert([['id' => 7, 'name' => 'Admin', 'color' => 'red', 'created_at' => $ts, 'updated_at' => $ts]]);
        $c->table('life_log_categories')->insert([['id' => 3, 'name' => 'Cat', 'icon' => 'i', 'color' => 'blue', 'created_at' => $ts, 'updated_at' => $ts]]);
        $c->table('users')->insert([
            ['id' => 40, 'name' => 'Admin', 'email' => 'Admin@Example.COM', 'password' => Hash::make('secret-pass'), 'created_at' => $ts, 'updated_at' => $ts, 'role_id' => 7],
            ['id' => 41, 'name' => 'Bot', 'email' => 'bot@example.com', 'password' => 'x', 'created_at' => $ts, 'updated_at' => $ts, 'role_id' => null],
        ]);
        $c->table('life_logs')->insert([
            ['id' => 11, 'date' => '2023-05-01', 'message' => 'a', 'category_id' => 3, 'created_at' => $ts, 'updated_at' => $ts],
            ['id' => 12, 'date' => '2023-05-02', 'message' => 'b', 'category_id' => 3, 'created_at' => $ts, 'updated_at' => $ts],
        ]);
    }

    public function test_refuses_to_run_on_non_pgsql_targets(): void
    {
        if ($this->isPgsql()) {
            $this->markTestSkipped('Only applies to sqlite targets.');
        }

        $this->artisan('app:import-from-mysql')
            ->expectsOutput('The target connection must be pgsql or mysql; refusing to run.')
            ->assertFailed();
    }

    public function test_requires_force_in_production(): void
    {
        if (! $this->isPgsql()) {
            $this->markTestSkipped('Requires a pgsql or mysql target.');
        }

        $this->app['env'] = 'production';

        $this->artisan('app:import-from-mysql')
            ->expectsOutput('Running in production requires --force.')
            ->assertFailed();

        // Restore so the teardown rollback does not prompt for confirmation.
        $this->app['env'] = 'testing';
    }

    public function test_imports_filtered_rows_preserving_ids_and_lowercasing_emails(): void
    {
        if (! $this->isPgsql()) {
            $this->markTestSkipped('Requires a pgsql or mysql target.');
        }

        $this->seedSource();

        $this->artisan('app:import-from-mysql')->assertSuccessful();

        $this->assertSame(1, DB::table('roles')->count());
        $this->assertSame(7, (int) DB::table('roles')->value('id'));
        $this->assertSame(1, DB::table('life_log_categories')->count());
        $this->assertSame(1, DB::table('users')->count());
        $this->assertSame('admin@example.com', DB::table('users')->value('email'));
        $this->assertSame(2, DB::table('life_logs')->count());
        $this->assertSame('2023-01-02 03:04:05', substr((string) DB::table('life_logs')->where('id', 11)->value('created_at'), 0, 19));

        // Sequences were reset past the imported ids.
        $this->assertSame(41, User::factory()->create()->id);

        // The imported user can authenticate.
        $this->assertTrue(auth()->validate(['email' => 'admin@example.com', 'password' => 'secret-pass']));
    }

    public function test_refuses_when_source_and_target_are_the_same_database(): void
    {
        if (! $this->isPgsql()) {
            $this->markTestSkipped('Requires a pgsql or mysql target.');
        }

        $this->artisan('app:import-from-mysql', ['--source' => DB::connection()->getName()])
            ->assertFailed();
    }

    public function test_refuses_a_non_mysql_source(): void
    {
        if (! $this->isPgsql()) {
            $this->markTestSkipped('Requires a pgsql or mysql target.');
        }

        $this->artisan('app:import-from-mysql', ['--source' => 'pgsql'])
            ->expectsOutput('The source connection must use the mysql driver; refusing to run.')
            ->assertFailed();
    }

    public function test_refuses_to_truncate_when_a_source_table_is_empty(): void
    {
        if (! $this->isPgsql()) {
            $this->markTestSkipped('Requires a pgsql or mysql target.');
        }

        $this->seedSource(true);
        $rolesBefore = DB::table('roles')->count();

        $this->artisan('app:import-from-mysql')
            ->expectsOutput('Source table roles has no rows to import; refusing to truncate the target.')
            ->assertFailed();

        $this->assertSame($rolesBefore, DB::table('roles')->count());
    }
}
