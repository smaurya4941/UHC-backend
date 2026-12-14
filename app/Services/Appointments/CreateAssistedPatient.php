<?php

namespace App\Services\Appointments;

use App\Enums\ConsentPurpose;
use App\Exceptions\ApiException;
use App\Models\Consent;
use App\Models\PatientProfile;
use App\Models\User;
use App\Support\Audit;
use App\Support\Mask;
use App\Support\Settings;
use Illuminate\Support\Facades\DB;

/**
 * Reception creates a record for a patient without a login (FR-REC-001, P4-08).
 * Staff record the adult declaration on the patient's behalf (D02-16). A possible
 * duplicate (same phone or email) is reported first so staff can reuse the record.
 */
class CreateAssistedPatient
{
    /** @param array<string, mixed> $in validated AssistedPatientRequest data */
    public function handle(User $actor, array $in, ?string $ip = null): PatientProfile
    {
        if (! ($in['confirm_new'] ?? false)) {
            $matches = PatientProfile::with('user')
                ->where(fn ($q) => $q->where('phone', $in['phone'])->when($in['email'] ?? null, fn ($q, $email) => $q->orWhere('email', $email))
                    ->orWhereHas('user', fn ($u) => $u->where('phone', $in['phone'])->when($in['email'] ?? null, fn ($q, $email) => $q->orWhere('email', $email))))
                ->limit(5)->get();
            if ($matches->isNotEmpty()) {
                throw new ApiException(409, 'POSSIBLE_DUPLICATE', 'A patient with this phone or email already exists. Reuse that record, or confirm to create a new one.', details: [
                    'matches' => $matches->map(fn (PatientProfile $p) => ['id' => (string) $p->id, 'name' => $p->displayName(), 'phone' => Mask::phone($p->contactPhone()), 'assisted' => $p->isAssisted()])->all(),
                ]);
            }
        }

        return DB::transaction(function () use ($actor, $in, $ip) {
            $patient = new PatientProfile(array_intersect_key($in, array_flip(['date_of_birth', 'gender'])));
            $patient->full_name = trim($in['full_name']);
            $patient->phone = $in['phone'];
            $patient->email = $in['email'] ?? null;
            $patient->created_by = $actor->id;
            $patient->save();
            Consent::create([
                'patient_profile_id' => $patient->id,
                'purpose' => ConsentPurpose::AdultDeclaration,
                'version' => Settings::get('legal.adult_declaration_version'),
                'accepted_at' => now(),
                'actor_id' => $actor->id,
                'ip_address' => $ip,
            ]);
            Audit::record('patient.assisted_created', $patient, null, ['assisted' => true]);

            return $patient;
        });
    }
}
