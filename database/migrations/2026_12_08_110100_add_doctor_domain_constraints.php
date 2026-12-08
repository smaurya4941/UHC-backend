<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private function constraints(): array
    {
        $interval = 'starts_at >= 0 AND starts_at < ends_at AND ends_at <= \'24:00:00\' AND (allows_online = 1 OR allows_in_clinic = 1)';

        return [
            'doctor_profiles' => ['doctor_verification_state' => "verification_status IN ('draft','pending_review','verified','rejected','revoked')", 'doctor_published_state' => "published_at IS NULL OR (verification_status='verified' AND photo_approved=1)"],
            'doctor_documents' => ['doctor_scan_state' => "scan_status IN ('pending','clean','rejected')", 'doctor_evidence_kind' => "kind IN ('registration','qualification')"],
            'weekly_availabilities' => ['weekly_interval_bounds' => $interval.' AND weekday BETWEEN 1 AND 7'],
            'exception_intervals' => ['exception_interval_bounds' => $interval],
            'doctor_services' => ['doctor_consultation_mode' => "mode IN ('online','in_clinic')", 'doctor_slot_duration' => 'duration_minutes IN (10,15,20,30,45,60)'],
        ];
    }

    public function up(): void
    {
        foreach ($this->constraints() as $table => $constraints) {
            foreach ($constraints as $name => $expression) {
                DB::statement("ALTER TABLE $table ADD CONSTRAINT $name CHECK ($expression)");
            }
        }
    }

    public function down(): void
    {
        $drop = DB::connection()->getDriverName() === 'mariadb' ? 'DROP CONSTRAINT' : 'DROP CHECK';
        foreach ($this->constraints() as $table => $constraints) {
            foreach (array_keys($constraints) as $name) {
                DB::statement("ALTER TABLE $table $drop $name");
            }
        }
    }
};
