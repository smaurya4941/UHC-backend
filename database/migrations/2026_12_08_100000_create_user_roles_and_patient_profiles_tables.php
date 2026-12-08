<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Roles are fixed in code (App\Enums\Role, decision D-06/D-16), so there is no roles table.
        Schema::create('user_roles', function (Blueprint $table) {
            $table->id();
            // A role grant is a pure junction row: removing a user (never done in practice) removes it.
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // patient | doctor | receptionist | admin
            $table->string('role', 20);
            $table->timestamps();

            $table->unique(['user_id', 'role']);
            $table->index('role');
        });

        // One per patient account. Assisted (no-login) records arrive with the reception phase,
        // which will make user_id nullable and add name/phone columns (FR-AUTH-013).
        Schema::create('patient_profiles', function (Blueprint $table) {
            $table->id();
            // RESTRICT: patient history must never disappear with a user row.
            $table->foreignId('user_id')->unique()->constrained()->restrictOnDelete();
            $table->date('date_of_birth')->nullable();
            $table->string('gender', 20)->nullable();
            $table->string('address', 255)->nullable();
            $table->string('emergency_contact_name', 150)->nullable();
            $table->string('emergency_contact_phone', 20)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('patient_profiles');
        Schema::dropIfExists('user_roles');
    }
};
