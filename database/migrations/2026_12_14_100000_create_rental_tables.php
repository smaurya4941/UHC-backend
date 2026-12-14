<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 9 (gate G-09): Rent a Clinic. Building/floor/clinic inventory, facilities, images, enquiries,
 * visits, tenants, reservations (holds), allocations (tenancies) and maintenance blocks.
 *
 * - Rental periods are local DATEs, half-open [starts_on, ends_on): the end day is the first day
 *   the clinic is free again (RULE-RENT-15). Business times stay UTC DATETIME.
 * - Overlaps are prevented by locking the clinic row (and its linked consultation room), not by indexes.
 * - `clinics.consultation_room_id` links a rentable clinic to the Phase 7 consultation room that is the
 *   same physical space, so tenancies and in-clinic appointments share ONE conflict engine.
 * - Occupancy is never stored: it is derived from reservations, allocations and blocks.
 */
return new class extends Migration
{
    /** @return array<string, array<string, string>> */
    private function constraints(): array
    {
        return [
            'clinics' => [
                'clinic_area' => 'area_sqft > 0',
                'clinic_status' => "operational_status IN ('active','maintenance','inactive')",
            ],
            'clinic_blocks' => ['block_interval' => 'starts_on < ends_on'],
            'rental_enquiries' => [
                'enquiry_status' => "status IN ('new','contacted','visit_scheduled','under_discussion','accepted','rejected','withdrawn')",
            ],
            'rental_visits' => [
                'visit_status' => "status IN ('requested','scheduled','completed','cancelled','no_show')",
            ],
            'clinic_reservations' => [
                'reservation_interval' => 'starts_on < ends_on',
                'reservation_status' => "status IN ('active','converted','released','expired')",
            ],
            'clinic_allocations' => [
                'allocation_interval' => 'starts_on < ends_on',
                'allocation_status' => "status IN ('scheduled','active','ended','terminated','cancelled')",
                'allocation_effective_end' => 'effective_end IS NULL OR (effective_end > starts_on AND effective_end <= ends_on)',
            ],
        ];
    }

    public function up(): void
    {
        Schema::create('buildings', function (Blueprint $table) {
            $table->id();
            $table->string('name', 150)->unique();
            $table->text('address');
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->index('active');
        });

        Schema::create('floors', function (Blueprint $table) {
            $table->id();
            $table->foreignId('building_id')->constrained()->restrictOnDelete();
            $table->smallInteger('number');
            $table->string('label', 80);
            $table->timestamps();
            $table->unique(['building_id', 'number']);
            // Referenced by clinics' composite key: a clinic can never point at another building's floor.
            $table->unique(['id', 'building_id']);
        });

        Schema::create('facilities', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique();
            $table->string('icon', 40)->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('clinics', function (Blueprint $table) {
            $table->id();
            $table->foreignId('building_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('floor_id');
            $table->string('room_number', 30);
            $table->string('slug', 150)->unique();
            $table->string('title', 150);
            $table->decimal('area_sqft', 8, 2);
            $table->text('description')->nullable();
            $table->string('furnishing', 80)->nullable();
            // Stored operational state. Occupancy is derived, publication is independent (FR-CLN-011).
            $table->string('operational_status', 16)->default('active');
            $table->boolean('published')->default(false);
            $table->unsignedBigInteger('rent_minor')->nullable();
            $table->unsignedBigInteger('deposit_minor')->nullable();
            $table->boolean('show_price')->default(false);
            $table->date('available_from')->nullable();
            $table->text('internal_notes')->nullable();
            // The Phase 7 consultation room that is this same physical space (nullable, one clinic per room).
            $table->foreignId('consultation_room_id')->nullable()->unique()->constrained()->restrictOnDelete();
            // Optimistic-lock counter: edits made from a stale screen are rejected (409 STALE_RECORD).
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['building_id', 'room_number']);
            $table->index(['published', 'operational_status']);
            $table->foreign(['floor_id', 'building_id'])->references(['id', 'building_id'])->on('floors')->restrictOnDelete();
        });

        Schema::create('clinic_facilities', function (Blueprint $table) {
            $table->foreignId('clinic_id')->constrained()->cascadeOnDelete();
            $table->foreignId('facility_id')->constrained()->restrictOnDelete();
            $table->primary(['clinic_id', 'facility_id']);
        });

        Schema::create('clinic_specialties', function (Blueprint $table) {
            $table->foreignId('clinic_id')->constrained()->cascadeOnDelete();
            $table->foreignId('specialization_id')->constrained()->restrictOnDelete();
            $table->primary(['clinic_id', 'specialization_id']);
        });

        Schema::create('clinic_images', function (Blueprint $table) {
            $table->id();
            $table->foreignId('clinic_id')->constrained()->restrictOnDelete();
            $table->string('storage_key')->unique();
            $table->string('mime', 40);
            $table->string('alt_text', 180);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            $table->index(['clinic_id', 'sort_order']);
        });

        Schema::create('clinic_blocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('clinic_id')->constrained()->restrictOnDelete();
            $table->date('starts_on');
            $table->date('ends_on');
            $table->string('reason', 255);
            // Emergency blocks may overlap existing commitments (flagged, never auto-cancelled).
            $table->boolean('emergency')->default(false);
            $table->dateTime('released_at')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->index(['clinic_id', 'starts_on', 'ends_on']);
        });

        Schema::create('rental_enquiries', function (Blueprint $table) {
            $table->id();
            // Readable, non-sequential code such as ENQ-2026-483920. Never an access credential.
            $table->string('reference', 20)->unique();
            $table->foreignId('clinic_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('name', 150);
            $table->string('phone', 20);
            $table->string('email', 254)->nullable();
            $table->string('specialty', 150);
            $table->text('requirements')->nullable();
            $table->unsignedBigInteger('budget_minor')->nullable();
            $table->date('move_in')->nullable();
            $table->dateTime('preferred_visit')->nullable();
            $table->dateTime('consent_at');
            $table->string('consent_version', 40);
            $table->string('status', 24)->default('new');
            $table->dateTime('next_follow_up_at')->nullable();
            $table->foreignId('assigned_to')->nullable()->constrained('users')->restrictOnDelete();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
            $table->index(['status', 'created_at']);
            $table->index('next_follow_up_at');
            $table->index('phone');
        });

        // Append-only: a mistake is corrected with a new note.
        Schema::create('enquiry_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('enquiry_id')->constrained('rental_enquiries')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->text('note');
            $table->timestamp('created_at')->useCurrent();
            $table->index(['enquiry_id', 'created_at']);
        });

        Schema::create('rental_visits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('enquiry_id')->constrained('rental_enquiries')->restrictOnDelete();
            $table->foreignId('clinic_id')->nullable()->constrained()->restrictOnDelete();
            $table->dateTime('requested_at')->nullable();
            $table->dateTime('scheduled_at')->nullable();
            $table->string('status', 16);
            $table->foreignId('assigned_to')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->index(['status', 'scheduled_at']);
        });

        Schema::create('tenants', function (Blueprint $table) {
            $table->id();
            $table->string('name', 150);
            $table->string('phone', 20);
            $table->string('email', 254)->nullable();
            // Optional link to a UHC account (e.g. a doctor). Never grants any role.
            $table->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $table->dateTime('verified_at')->nullable();
            $table->foreignId('verified_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('verification_reference', 150)->nullable();
            $table->timestamps();
            $table->index('phone');
        });

        Schema::create('clinic_reservations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('clinic_id')->constrained()->restrictOnDelete();
            $table->foreignId('enquiry_id')->constrained('rental_enquiries')->restrictOnDelete();
            $table->date('starts_on');
            $table->date('ends_on');
            $table->dateTime('expires_at');
            $table->string('status', 16);
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('reason', 500)->nullable();
            $table->timestamps();
            $table->index(['clinic_id', 'status', 'starts_on', 'ends_on'], 'reservations_clinic_window');
            $table->index(['status', 'expires_at']);
        });

        Schema::create('clinic_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('clinic_id')->constrained()->restrictOnDelete();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('enquiry_id')->nullable()->constrained('rental_enquiries')->restrictOnDelete();
            $table->foreignId('reservation_id')->nullable()->unique()->constrained('clinic_reservations')->restrictOnDelete();
            $table->date('starts_on');
            $table->date('ends_on');
            // Agreed terms are a snapshot: later edits of the clinic's catalogue price never change them (FR-ALL-011).
            $table->unsignedBigInteger('rent_minor');
            $table->unsignedBigInteger('deposit_minor');
            $table->text('inclusions');
            $table->string('agreement_reference', 150);
            $table->dateTime('agreement_confirmed_at');
            $table->foreignId('verified_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('status', 16);
            $table->string('reason', 500)->nullable();
            $table->date('effective_end')->nullable();
            $table->timestamps();
            $table->index(['clinic_id', 'status', 'starts_on', 'ends_on'], 'allocations_clinic_window');
            $table->index(['status', 'ends_on']);
        });

        // Notification outbox rows can now be about a rental record instead of an appointment.
        Schema::table('notification_intents', function (Blueprint $table) {
            $table->string('subject_ref', 80)->nullable()->after('appointment_id');
        });

        foreach ($this->constraints() as $table => $constraints) {
            foreach ($constraints as $name => $expression) {
                DB::statement("ALTER TABLE $table ADD CONSTRAINT $name CHECK ($expression)");
            }
        }
    }

    public function down(): void
    {
        Schema::table('notification_intents', fn (Blueprint $table) => $table->dropColumn('subject_ref'));
        foreach (['clinic_allocations', 'clinic_reservations', 'tenants', 'rental_visits', 'enquiry_notes', 'rental_enquiries',
            'clinic_blocks', 'clinic_images', 'clinic_specialties', 'clinic_facilities', 'clinics', 'facilities', 'floors', 'buildings'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
