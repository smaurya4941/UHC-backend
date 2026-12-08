<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Identity core. Schema reviewed in Phase 4 r1.1 (docs/reference/database-schema.md §users).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name', 150);
            // Stored lower-cased by the model, so uniqueness is case-insensitive (FR-AUTH-003).
            $table->string('email', 254)->unique();
            $table->string('phone', 20)->nullable()->index();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            // active | suspended | inactive (App\Enums\UserStatus). Independent of email verification.
            $table->string('status', 20)->default('active')->index();

            // TOTP MFA (privileged roles). Secret and recovery-code hashes are encrypted with APP_KEY.
            $table->text('mfa_secret')->nullable();
            $table->text('mfa_recovery_codes')->nullable();
            $table->timestamp('mfa_confirmed_at')->nullable();
            // Last accepted 30-second time step: blocks replay of the same code.
            $table->unsignedBigInteger('mfa_last_used_step')->nullable();

            $table->timestamp('last_login_at')->nullable();
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('password_reset_tokens', function (Blueprint $table) {
            $table->string('email', 254)->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sessions');
        Schema::dropIfExists('password_reset_tokens');
        Schema::dropIfExists('users');
    }
};
