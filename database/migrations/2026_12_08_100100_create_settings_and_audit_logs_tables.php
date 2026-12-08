<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Admin-changeable business policies. Defaults and the allowlist live in config/uhc.php;
        // a row here overrides the default at runtime (App\Support\Settings).
        Schema::create('settings', function (Blueprint $table) {
            $table->id();
            $table->string('key', 100)->unique();
            $table->json('value');
            $table->foreignId('updated_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });

        // Append-only record of security and business events. No clinical content, no secrets.
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            // Null = system/console action.
            $table->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('action', 80)->index();
            // Polymorphic on purpose (no FK): audit rows outlive any entity type.
            $table->string('entity_type', 60)->nullable();
            $table->string('entity_id', 64)->nullable();
            $table->json('before_safe')->nullable();
            $table->json('after_safe')->nullable();
            $table->string('reason', 500)->nullable();
            $table->char('request_id', 36)->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['entity_type', 'entity_id', 'created_at']);
            $table->index(['actor_id', 'created_at']);
            $table->index('created_at');
        });

        // Append-only consent evidence (Terms, Privacy, adult declaration; later booking consent).
        Schema::create('consents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('patient_profile_id')->nullable()->constrained()->restrictOnDelete();
            // terms | privacy | adult_declaration | ... (App\Enums\ConsentPurpose)
            $table->string('purpose', 50);
            $table->string('version', 40);
            $table->timestamp('accepted_at');
            // Staff member who recorded it for an assisted patient; null when self-given.
            $table->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['user_id', 'purpose']);
            $table->index(['patient_profile_id', 'purpose']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('consents');
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('settings');
    }
};
