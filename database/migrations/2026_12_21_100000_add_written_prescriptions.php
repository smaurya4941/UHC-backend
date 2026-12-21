<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Written prescriptions (21 Dec 2026). A prescription version is either an uploaded file (as before) or written
 * by the doctor in the app. Written versions keep their clinical content encrypted in `content` (the model casts
 * it with `encrypted:array`) and have no file columns. Both kinds share one version sequence per appointment.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('prescriptions', function (Blueprint $table) {
            $table->string('format', 10)->default('file')->after('version');
            $table->mediumText('content')->nullable()->after('format');
            $table->string('storage_key', 120)->nullable()->change();
            $table->string('mime', 40)->nullable()->change();
            $table->unsignedInteger('size_bytes')->nullable()->change();
            $table->char('sha256', 64)->nullable()->change();
        });

        DB::statement("ALTER TABLE prescriptions ADD CONSTRAINT prescriptions_format CHECK (format IN ('file','written'))");
        DB::statement('ALTER TABLE prescriptions ADD CONSTRAINT prescriptions_shape CHECK ('
            ."(format = 'file' AND storage_key IS NOT NULL AND mime IS NOT NULL AND size_bytes IS NOT NULL AND sha256 IS NOT NULL AND content IS NULL)"
            ." OR (format = 'written' AND content IS NOT NULL AND storage_key IS NULL AND mime IS NULL AND size_bytes IS NULL AND sha256 IS NULL))");
    }

    public function down(): void
    {
        // Prescriptions are clinical records and are never deleted, so a rollback that would drop them is refused.
        if (DB::table('prescriptions')->where('format', 'written')->exists()) {
            throw new RuntimeException('Written prescriptions exist; this migration cannot be rolled back without losing them.');
        }

        DB::statement('ALTER TABLE prescriptions DROP CONSTRAINT prescriptions_shape');
        DB::statement('ALTER TABLE prescriptions DROP CONSTRAINT prescriptions_format');
        Schema::table('prescriptions', function (Blueprint $table) {
            $table->dropColumn(['format', 'content']);
            $table->string('storage_key', 120)->nullable(false)->change();
            $table->string('mime', 40)->nullable(false)->change();
            $table->unsignedInteger('size_bytes')->nullable(false)->change();
            $table->char('sha256', 64)->nullable(false)->change();
        });
    }
};
