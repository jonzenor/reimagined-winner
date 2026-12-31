<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Emails are stored lowercase so lookups behave the same on MySQL
     * (case-insensitive) and Postgres (case-sensitive).
     */
    public function up(): void
    {
        DB::table('users')->update(['email' => DB::raw('LOWER(email)')]);
    }

    public function down(): void
    {
        // Original casing cannot be restored.
    }
};
