<?php

namespace App\Services\Appointments;

use App\Exceptions\ApiException;
use App\Models\Appointment;
use App\Models\User;
use App\Policies\AppointmentPolicy;
use App\Support\ReferenceCode;

/** Finds an appointment the user may see, or throws 404 (never 403: existence does not leak). */
class AppointmentLookup
{
    public function __construct(private AppointmentPolicy $policy) {}

    public function forUser(User $user, string $reference): Appointment
    {
        $a = Appointment::with(['doctor', 'patient.user', 'pendingReschedule', 'meetingLink', 'paymentEvents'])
            ->where('reference', ReferenceCode::normalize($reference))->first();
        if (! $a || ! $this->policy->canView($user, $a)) {
            throw new ApiException(404, 'NOT_FOUND', 'Appointment not found.');
        }

        return $a;
    }
}
