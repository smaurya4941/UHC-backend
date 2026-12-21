<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Contact-us form (21 Dec 2026): a public, no-login message that the admin reads and follows up by phone or email.
 * Doctors also use it (or the rental enquiry form) to reach UHC; all checks happen offline, never on the site.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contact_messages', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 20)->unique();             // readable code such as MSG-2026-004211
            $table->string('name', 150);
            $table->string('email', 254)->nullable();
            $table->string('phone', 20)->nullable();
            $table->string('topic', 30);                            // ContactTopic-like free list, validated in the request
            $table->string('subject', 150)->nullable();
            $table->text('message');
            $table->dateTime('consent_at');
            $table->string('consent_version', 40);
            $table->string('status', 20)->default('new');
            $table->string('admin_note', 2000)->nullable();
            $table->foreignId('handled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('handled_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });

        DB::statement("ALTER TABLE contact_messages ADD CONSTRAINT contact_messages_status CHECK (status IN ('new','in_progress','resolved'))");
        DB::statement('ALTER TABLE contact_messages ADD CONSTRAINT contact_messages_reach CHECK (email IS NOT NULL OR phone IS NOT NULL)');
    }

    public function down(): void
    {
        Schema::dropIfExists('contact_messages');
    }
};
