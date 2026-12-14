<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 7 (gate G-07, decision D-25): appointments, their history, reschedule requests,
 * idempotency keys, notification intents and assisted (no-login) patient records.
 *
 * Business times are DATETIME in UTC, supplied by the application (P4-14).
 * Overlaps are prevented by locking the doctor row, not by indexes (RULE-APT-01).
 */
return new class extends Migration
{
    /** @return array<string, array<string, string>> */
    private function constraints(): array
    {
        return [
            'patient_profiles' => [
                'patient_identity' => 'user_id IS NOT NULL OR (full_name IS NOT NULL AND phone IS NOT NULL)',
            ],
            'appointments' => [
                'appointment_interval' => 'starts_at < ends_at',
                'appointment_status' => "status IN ('pending_confirmation','confirmed','in_progress','completed','cancelled','rejected','expired','no_show')",
                'appointment_mode' => "mode IN ('online','in_clinic')",
                'appointment_source' => "source IN ('patient','reception','admin')",
                'appointment_pending_expiry' => "status <> 'pending_confirmation' OR expires_at IS NOT NULL",
            ],
            'reschedule_requests' => [
                'reschedule_interval' => 'target_starts_at < target_ends_at',
                'reschedule_status' => "status IN ('pending','approved','rejected','withdrawn','expired')",
            ],
        ];
    }

    public function up(): void
    {
        // Assisted patients (P4-08, FR-REC-001): a record a receptionist creates for someone without a login.
        Schema::table('patient_profiles', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable()->change();
            $table->string('full_name', 150)->nullable()->after('user_id');
            $table->string('phone', 20)->nullable()->after('full_name');
            $table->string('email')->nullable()->after('phone');
            $table->foreignId('created_by')->nullable()->after('emergency_contact_phone')->constrained('users')->restrictOnDelete();
            $table->index('phone');
            $table->index('email');
        });

        Schema::create('appointments', function (Blueprint $table) {
            $table->id();
            // Readable, non-sequential code such as UHC-7K3Q9M (P4-27). Used in URLs; access is still checked.
            $table->string('reference', 12)->unique();
            $table->foreignId('doctor_id')->constrained('doctor_profiles')->restrictOnDelete();
            $table->foreignId('patient_id')->constrained('patient_profiles')->restrictOnDelete();
            // In-clinic only: the room assigned to the doctor when the booking was made.
            $table->foreignId('consultation_room_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('mode', 16);
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            // Snapshots taken at booking; never changed afterwards (RULE-APT-04).
            $table->unsignedSmallInteger('duration_minutes');
            $table->unsignedBigInteger('fee_minor');
            $table->string('location_snapshot')->nullable();
            $table->string('status', 32);
            $table->dateTime('expires_at')->nullable();
            $table->string('status_reason', 500)->nullable();
            $table->string('source', 16);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->string('consent_version', 40);
            $table->dateTime('consent_at');
            // Clinical content (FR-APT-023): encrypted, patient + assigned doctor only.
            $table->text('reason_for_visit')->nullable();
            $table->dateTime('checked_in_at')->nullable();
            $table->foreignId('checked_in_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('started_at')->nullable();
            $table->dateTime('completed_at')->nullable();
            $table->unsignedTinyInteger('reschedule_count')->default(0);
            $table->timestamps();

            $table->index(['doctor_id', 'status', 'starts_at', 'ends_at'], 'appointments_doctor_window');
            $table->index(['patient_id', 'starts_at']);
            $table->index(['consultation_room_id', 'starts_at', 'ends_at'], 'appointments_room_window');
            $table->index(['status', 'expires_at']);
            $table->index('starts_at');
        });

        // Append-only lifecycle record (FR-APT-017).
        Schema::create('appointment_history', function (Blueprint $table) {
            $table->id();
            $table->foreignId('appointment_id')->constrained()->restrictOnDelete();
            // Null = the system (expiry job).
            $table->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('event', 40);
            $table->string('from_status', 32)->nullable();
            $table->string('to_status', 32);
            $table->dateTime('old_starts_at')->nullable();
            $table->dateTime('old_ends_at')->nullable();
            $table->dateTime('new_starts_at')->nullable();
            $table->dateTime('new_ends_at')->nullable();
            $table->string('reason', 500)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['appointment_id', 'id']);
        });

        Schema::create('reschedule_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('appointment_id')->constrained()->restrictOnDelete();
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->dateTime('target_starts_at');
            $table->dateTime('target_ends_at');
            $table->string('status', 16);
            // Earlier of the original and target start: approval must happen before both (D02-05).
            $table->dateTime('expires_at');
            $table->string('reason', 500)->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('resolved_at')->nullable();
            $table->string('resolution_reason', 500)->nullable();
            // 1 while pending, NULL otherwise: the unique index allows one pending request per appointment (P4-23).
            $table->unsignedTinyInteger('pending_marker')->nullable()->storedAs("IF(status = 'pending', 1, NULL)");
            $table->timestamps();

            $table->unique(['appointment_id', 'pending_marker']);
            $table->index(['status', 'expires_at']);
        });

        // Retry deduplication (P4-18, D02-21). Only successful results are stored.
        Schema::create('idempotency_keys', function (Blueprint $table) {
            $table->id();
            $table->char('scope_hash', 64);
            $table->string('operation', 80);
            $table->char('key_hash', 64);
            $table->char('request_hash', 64);
            $table->unsignedSmallInteger('response_code');
            $table->string('resource_ref', 80);
            $table->dateTime('expires_at');
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['scope_hash', 'operation', 'key_hash']);
            $table->index('expires_at');
        });

        // Outbox written in the same transaction as the change. Delivery (email/dashboard) is Phase 8 (G-08).
        Schema::create('notification_intents', function (Blueprint $table) {
            $table->id();
            $table->string('event', 60);
            $table->foreignId('recipient_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('appointment_id')->nullable()->constrained()->restrictOnDelete();
            $table->dateTime('processed_at')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['processed_at', 'id']);
        });

        foreach ($this->constraints() as $table => $constraints) {
            foreach ($constraints as $name => $expression) {
                DB::statement("ALTER TABLE $table ADD CONSTRAINT $name CHECK ($expression)");
            }
        }
    }

    public function down(): void
    {
        $drop = DB::connection()->getDriverName() === 'mariadb' ? 'DROP CONSTRAINT' : 'DROP CHECK';
        DB::statement("ALTER TABLE patient_profiles $drop patient_identity");

        foreach (['notification_intents', 'idempotency_keys', 'reschedule_requests', 'appointment_history', 'appointments'] as $table) {
            Schema::dropIfExists($table);
        }

        // Assisted records cannot survive the rollback: they have no account to belong to.
        DB::table('consents')->whereIn('patient_profile_id', DB::table('patient_profiles')->whereNull('user_id')->select('id'))->delete();
        DB::table('patient_profiles')->whereNull('user_id')->delete();

        Schema::table('patient_profiles', function (Blueprint $table) {
            $table->dropIndex(['phone']);
            $table->dropIndex(['email']);
            $table->dropConstrainedForeignId('created_by');
            $table->dropColumn(['full_name', 'phone', 'email']);
            $table->foreignId('user_id')->nullable(false)->change();
        });
    }
};
