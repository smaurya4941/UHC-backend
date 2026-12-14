<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 8 (gate G-08 / D-26): meeting links, prescriptions, manual payment events, notifications.
 *
 * The framework's default `notifications` table (morph + data, created in Phase 5 and never written)
 * is replaced by the UHC shape: one row per (user, event key), plus a delivery row per channel.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('meeting_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('appointment_id')->unique()->constrained()->restrictOnDelete();
            $table->string('provider', 30);
            $table->text('url');                                   // encrypted by the model cast
            $table->dateTime('extended_until')->nullable();
            $table->boolean('reconfirm_needed')->default(false);   // set when an approved reschedule moved the time
            $table->dateTime('revoked_at')->nullable();
            $table->foreignId('set_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });

        Schema::create('prescriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('appointment_id')->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('version');
            $table->string('storage_key', 120)->unique();
            $table->string('mime', 40);
            $table->unsignedInteger('size_bytes');
            $table->char('sha256', 64);
            $table->string('scan_status', 20)->default('pending'); // real scanning is Phase 10 (P4-17)
            $table->string('correction_reason', 500)->nullable();
            $table->dateTime('superseded_at')->nullable();
            $table->foreignId('uploaded_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['appointment_id', 'version']);
        });

        // Append-only ledger (FR-PAY). Status is derived from the ordered events under the appointment lock.
        Schema::create('payment_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('appointment_id')->constrained()->restrictOnDelete();
            $table->string('type', 20);                            // received | reversed | refunded
            $table->unsignedInteger('amount_minor');               // paise
            $table->string('method', 20)->nullable();              // received only
            $table->string('reference', 80)->nullable();
            $table->string('note', 255)->nullable();
            $table->dateTime('received_at')->nullable();
            $table->foreignId('prior_event_id')->nullable()->unique()->constrained('payment_events')->restrictOnDelete();
            $table->string('reason', 500)->nullable();
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['appointment_id', 'id']);
        });

        Schema::dropIfExists('notifications');
        Schema::create('notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('event_key', 120);                      // e.g. "intent:42": one notification per (user, event)
            $table->string('event', 60);
            $table->string('title', 150);
            $table->string('body', 400);
            $table->string('link', 200)->nullable();
            $table->dateTime('read_at')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['user_id', 'event_key']);
            $table->index(['user_id', 'read_at', 'created_at']);
        });

        Schema::create('notification_deliveries', function (Blueprint $table) {
            $table->id();
            $table->uuid('notification_id');
            $table->foreign('notification_id')->references('id')->on('notifications')->cascadeOnDelete();
            $table->string('channel', 10);                         // email | in_app
            $table->string('status', 10)->default('pending');      // pending | sent | failed | skipped
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->dateTime('next_attempt_at')->nullable();
            $table->string('last_error', 200)->nullable();
            $table->dateTime('sent_at')->nullable();
            $table->timestamps();

            $table->unique(['notification_id', 'channel']);
            $table->index(['status', 'next_attempt_at']);
        });

        foreach ([
            'prescriptions' => ['prescriptions_scan_status' => "scan_status IN ('pending','clean','rejected')", 'prescriptions_size' => 'size_bytes > 0'],
            'payment_events' => [
                'payment_events_type' => "type IN ('received','reversed','refunded')",
                'payment_events_amount' => 'amount_minor > 0',
                'payment_events_method' => "method IS NULL OR method IN ('cash','upi','card_offline','other')",
                'payment_events_shape' => "(type = 'received' AND method IS NOT NULL AND prior_event_id IS NULL) OR (type <> 'received' AND prior_event_id IS NOT NULL AND reason IS NOT NULL)",
            ],
            'notification_deliveries' => [
                'deliveries_channel' => "channel IN ('email','in_app')",
                'deliveries_status' => "status IN ('pending','sent','failed','skipped')",
            ],
        ] as $table => $constraints) {
            foreach ($constraints as $name => $expression) {
                DB::statement("ALTER TABLE $table ADD CONSTRAINT $name CHECK ($expression)");
            }
        }
    }

    public function down(): void
    {
        foreach (['notification_deliveries', 'notifications', 'payment_events', 'prescriptions', 'meeting_links'] as $table) {
            Schema::dropIfExists($table);
        }
        // Restore the framework default so earlier migrations stay consistent.
        Schema::create('notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->morphs('notifiable');
            $table->text('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });
    }
};
