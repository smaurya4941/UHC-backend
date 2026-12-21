<?php

namespace App\Services\Appointments;

use App\Enums\VerificationStatus;
use App\Exceptions\ApiException;
use App\Models\DoctorProfile;

/**
 * Re-reads the doctor's account and verification inside the doctor row lock (D-25:
 * users rows are not locked; their status is re-read). New bookings additionally
 * require a public, bookable profile.
 */
class DoctorAvailability
{
    /** For a new booking: the profile must be published and complete (DoctorProfile::visible). */
    public function assertBookable(DoctorProfile $doctor): void
    {
        if (! DoctorProfile::visible()->whereKey($doctor->id)->exists()) {
            throw new ApiException(409, 'DOCTOR_UNAVAILABLE', 'This doctor is not taking bookings right now.');
        }
    }

    /**
     * For confirming or moving an existing booking. Unpublishing alone does not block it:
     * existing obligations are reviewed, not cancelled (FR-DOC-013).
     */
    public function assertActive(DoctorProfile $doctor): void
    {
        $doctor->load('user');
        if (! $doctor->user->isActive() || $this->verificationBlocks($doctor)) {
            throw new ApiException(409, 'DOCTOR_UNAVAILABLE', 'This doctor cannot take appointments right now.');
        }
    }

    /** With the simplified onboarding only a revoked (legacy) doctor is blocked; otherwise the doctor must be verified. */
    private function verificationBlocks(DoctorProfile $doctor): bool
    {
        return config('uhc.doctor_verification')
            ? $doctor->verification_status !== VerificationStatus::Verified
            : $doctor->verification_status === VerificationStatus::Revoked;
    }
}
