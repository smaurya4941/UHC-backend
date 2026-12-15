<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('specializations')->insertOrIgnore([
            'name' => 'Dentistry',
            'slug' => 'dentistry',
            'active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        // Keep catalogue entries that may already be assigned to doctors or clinic rooms.
    }
};
