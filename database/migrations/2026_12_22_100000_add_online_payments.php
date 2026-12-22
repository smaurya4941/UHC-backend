<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Prepaid booking with Razorpay (22 December 2026, owner decision; supersedes D-02 "no payment gateway").
 *
 * - appointments: new status `awaiting_payment` (the slot is held while the patient pays; expires_at = end of the hold),
 *   and `requested_at` (when the request reached the doctor: payment done, or no payment needed).
 *   Requests waiting for the doctor no longer expire, so existing pending rows lose their expires_at.
 * - payment_events: online receipts (method `razorpay`, gateway ids). recorded_by is null for them: no staff member
 *   recorded the money, the gateway did.
 * - payment_orders: one row per Razorpay order (the gateway's side of a payment attempt).
 * - payment_webhook_events: every webhook delivery, deduplicated by Razorpay's event id.
 */
return new class extends Migration
{
    private function drop(string $table, string $constraint): void
    {
        // DROP CONSTRAINT works on MariaDB and MySQL 8.0.19+. Never pick by driver name: the server runs MariaDB
        // through the `mysql` connection, and MariaDB rejects DROP CHECK (22 Dec 2026 failed deploy).
        DB::statement("ALTER TABLE $table DROP CONSTRAINT $constraint");
    }

    private function check(string $table, string $name, string $expression): void
    {
        DB::statement("ALTER TABLE $table ADD CONSTRAINT $name CHECK ($expression)");
    }

    public function up(): void
    {
        // MariaDB cannot roll back DDL, so a failed first run (22 Dec 2026 on the server: the expires_at update below
        // ran before the old check was dropped) leaves the column behind. Re-running must skip what already exists.
        if (! Schema::hasColumn('appointments', 'requested_at')) {
            Schema::table('appointments', function (Blueprint $table) {
                $table->dateTime('requested_at')->nullable()->after('expires_at');
            });
        }
        if (! Schema::hasIndex('appointments', ['doctor_id', 'requested_at'])) {
            Schema::table('appointments', function (Blueprint $table) {
                $table->index(['doctor_id', 'requested_at']);
            });
        }
        // Everything that already exists reached the doctor when it was created.
        DB::table('appointments')->whereNull('requested_at')->update(['requested_at' => DB::raw('created_at')]);

        // Drop the old checks BEFORE clearing expires_at: appointment_pending_expiry forbids a pending row without one.
        $this->drop('appointments', 'appointment_status');
        $this->drop('appointments', 'appointment_pending_expiry');
        // Owner decision: a request waits for the doctor's answer and never expires.
        DB::table('appointments')->where('status', 'pending_confirmation')->update(['expires_at' => null]);

        $this->check('appointments', 'appointment_status', "status IN ('awaiting_payment','pending_confirmation','confirmed','in_progress','completed','cancelled','rejected','expired','no_show')");
        $this->check('appointments', 'appointment_payment_hold', "status <> 'awaiting_payment' OR expires_at IS NOT NULL");

        Schema::table('payment_events', function (Blueprint $table) {
            $table->string('gateway', 20)->nullable()->after('method');
            // Razorpay ids are "pay_" / "order_" + 14 characters; 40 leaves room.
            $table->string('gateway_payment_id', 40)->nullable()->unique()->after('gateway');
            $table->string('gateway_order_id', 40)->nullable()->after('gateway_payment_id');
            $table->foreignId('recorded_by')->nullable()->change();
        });
        $this->drop('payment_events', 'payment_events_method');
        $this->check('payment_events', 'payment_events_method', "method IS NULL OR method IN ('cash','upi','card_offline','other','razorpay')");
        $this->check('payment_events', 'payment_events_gateway', "type <> 'received' OR ((method = 'razorpay') = (gateway IS NOT NULL AND gateway_payment_id IS NOT NULL))");
        $this->check('payment_events', 'payment_events_recorder', 'recorded_by IS NOT NULL OR gateway IS NOT NULL');

        Schema::create('payment_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('appointment_id')->constrained()->restrictOnDelete();
            $table->string('gateway', 20);                         // razorpay
            $table->string('gateway_order_id', 40)->unique();
            $table->unsignedInteger('amount_minor');               // paise
            $table->char('currency', 3);
            $table->string('status', 16);                          // created | paid | failed
            $table->string('gateway_payment_id', 40)->nullable();  // the payment that paid (or last failed) this order
            $table->string('payment_method', 30)->nullable();      // card | upi | netbanking | wallet … (from Razorpay)
            $table->string('failure_code', 60)->nullable();
            $table->string('failure_reason', 255)->nullable();
            $table->unsignedSmallInteger('failed_attempts')->default(0);
            // A second payment for an appointment that was already paid (two tabs, two orders): money to return by hand.
            $table->boolean('duplicate')->default(false);
            $table->dateTime('paid_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['appointment_id', 'id']);
            $table->index(['status', 'created_at']);
        });
        $this->check('payment_orders', 'payment_orders_status', "status IN ('created','paid','failed')");
        $this->check('payment_orders', 'payment_orders_amount', 'amount_minor > 0');

        Schema::create('payment_webhook_events', function (Blueprint $table) {
            $table->id();
            $table->string('gateway', 20);
            $table->string('event_id', 60);                        // X-Razorpay-Event-Id: same id on every retry
            $table->string('event', 60);
            $table->string('gateway_order_id', 40)->nullable();
            $table->string('gateway_payment_id', 40)->nullable();
            $table->string('status', 12);                          // received | processed | ignored | failed
            $table->string('error', 255)->nullable();
            $table->dateTime('received_at');
            $table->dateTime('processed_at')->nullable();

            $table->unique(['gateway', 'event_id']);
            $table->index('gateway_order_id');
        });
    }

    public function down(): void
    {
        // Online receipts cannot be represented by the old schema. Rolling back with real online payments loses money
        // records, so refuse before changing anything.
        if (DB::table('payment_events')->whereNotNull('gateway')->exists() || DB::table('appointments')->where('status', 'awaiting_payment')->exists()) {
            throw new RuntimeException('Online payments exist; this migration cannot be rolled back without losing payment records.');
        }
        Schema::dropIfExists('payment_webhook_events');
        Schema::dropIfExists('payment_orders');

        $this->drop('payment_events', 'payment_events_recorder');
        $this->drop('payment_events', 'payment_events_gateway');
        $this->drop('payment_events', 'payment_events_method');
        Schema::table('payment_events', function (Blueprint $table) {
            $table->dropUnique(['gateway_payment_id']);
            $table->dropColumn(['gateway', 'gateway_payment_id', 'gateway_order_id']);
            $table->foreignId('recorded_by')->nullable(false)->change();
        });
        $this->check('payment_events', 'payment_events_method', "method IS NULL OR method IN ('cash','upi','card_offline','other')");

        $this->drop('appointments', 'appointment_payment_hold');
        $this->drop('appointments', 'appointment_status');
        // Pending rows need an expiry again under the old rule: give them their start time.
        DB::table('appointments')->where('status', 'pending_confirmation')->whereNull('expires_at')->update(['expires_at' => DB::raw('starts_at')]);
        $this->check('appointments', 'appointment_status', "status IN ('pending_confirmation','confirmed','in_progress','completed','cancelled','rejected','expired','no_show')");
        $this->check('appointments', 'appointment_pending_expiry', "status <> 'pending_confirmation' OR expires_at IS NOT NULL");
        Schema::table('appointments', function (Blueprint $table) {
            $table->dropIndex(['doctor_id', 'requested_at']);
            $table->dropColumn('requested_at');
        });
    }
};
