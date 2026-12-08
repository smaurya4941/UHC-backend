<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_invitations', function (Blueprint $table) {
            $table->foreignId('user_id')->primary()->constrained()->restrictOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->dateTime('expires_at');
            $table->timestamps();
        });
        foreach (['specializations', 'languages', 'consultation_rooms'] as $catalog) {
            Schema::create($catalog, function (Blueprint $table) {
                $table->id();
                $table->string('name', 120)->unique();
                $table->string('slug', 140)->unique();
                $table->boolean('active')->default(true);
                $table->timestamps();
            });
        }
        Schema::create('doctor_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->restrictOnDelete();
            $table->string('slug')->unique();
            $table->string('legal_name');
            $table->string('registration_number', 100)->nullable();
            $table->string('council', 120)->nullable();
            $table->unique(['council', 'registration_number']);
            $table->text('qualifications')->nullable();
            $table->text('biography')->nullable();
            $table->unsignedSmallInteger('experience_years')->nullable();
            $table->string('photo_key')->nullable();
            $table->boolean('photo_approved')->default(false);
            $table->string('verification_status', 24)->default('draft');
            $table->dateTime('published_at')->nullable();
            $table->unsignedInteger('display_order')->default(0);
            $table->unsignedInteger('version')->default(1);
            $table->string('review_reason', 500)->nullable();
            $table->foreignId('consultation_room_id')->nullable()->constrained()->restrictOnDelete();
            $table->timestamps();
            $table->index(['verification_status', 'published_at', 'display_order'], 'doctor_directory_visibility');
        });
        foreach (['specialization', 'language'] as $kind) {
            Schema::create('doctor_'.$kind.'s', function (Blueprint $table) use ($kind) {
                $table->foreignId('doctor_id')->constrained('doctor_profiles')->cascadeOnDelete();
                $table->foreignId($kind.'_id')->constrained()->restrictOnDelete();
                $table->primary(['doctor_id', $kind.'_id']);
            });
        }
        Schema::create('doctor_services', function (Blueprint $table) {
            $table->id();
            $table->foreignId('doctor_id')->constrained('doctor_profiles')->restrictOnDelete();
            $table->string('mode', 16);
            $table->unsignedBigInteger('fee_minor');
            $table->unsignedSmallInteger('duration_minutes')->default(20);
            $table->boolean('enabled')->default(true);
            $table->unique(['doctor_id', 'mode']);
            $table->timestamps();
        });
        Schema::create('doctor_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('doctor_id')->constrained('doctor_profiles')->restrictOnDelete();
            $table->foreignId('uploaded_by')->constrained('users')->restrictOnDelete();
            $table->string('kind', 32);
            $table->string('storage_key')->unique();
            $table->string('mime', 80);
            $table->unsignedInteger('size_bytes');
            $table->char('sha256', 64);
            $table->string('scan_status', 16)->default('pending');
            $table->timestamps();
        });
        Schema::create('schedule_exceptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('doctor_id')->constrained('doctor_profiles')->restrictOnDelete();
            $table->date('local_date');
            $table->string('reason')->nullable();
            $table->unique(['doctor_id', 'local_date']);
        });
        foreach (['weekly_availabilities', 'exception_intervals'] as $name) {
            Schema::create($name, function (Blueprint $table) use ($name) {
                $table->id();
                if ($name === 'weekly_availabilities') {
                    $table->foreignId('doctor_id')->constrained('doctor_profiles')->restrictOnDelete();
                    $table->unsignedTinyInteger('weekday');
                    $table->index(['doctor_id', 'weekday']);
                } else {
                    $table->foreignId('exception_id')->constrained('schedule_exceptions')->restrictOnDelete();
                }
                $table->time('starts_at');
                $table->time('ends_at');
                $table->boolean('allows_online');
                $table->boolean('allows_in_clinic');
            });
        }
    }

    public function down(): void
    {
        foreach (['exception_intervals', 'weekly_availabilities', 'schedule_exceptions', 'doctor_documents', 'doctor_services', 'doctor_languages', 'doctor_specializations', 'doctor_profiles', 'consultation_rooms', 'languages', 'specializations', 'account_invitations'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
