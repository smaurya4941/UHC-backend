<?php

namespace App\Services\Appointments;

use App\Enums\AppointmentSource;
use App\Enums\AppointmentStatus;
use App\Enums\ConsentPurpose;
use App\Enums\ConsultationMode;
use App\Enums\Permission;
use App\Exceptions\ApiException;
use App\Models\Appointment;
use App\Models\Consent;
use App\Models\ConsultationRoom;
use App\Models\DoctorProfile;
use App\Models\PatientProfile;
use App\Models\User;
use App\Services\Doctors\GenerateSlots;
use App\Services\Payments\OnlinePayments;
use App\Services\Rentals\ClinicLock;
use App\Support\ReferenceCode;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Creates a pending appointment (FR-APT-001…009, 013, 019, 021), self-booked by a patient
 * or assisted by reception/admin. Staff may "Book & confirm": create + confirm in one
 * transaction with two recorded transitions (D02-18).
 *
 * Concurrency (RULE-APT-01, Phase 4 §7, D-25): inside one transaction, lock the doctor row,
 * then the room (in-clinic), then the patient row; re-read account and publication state;
 * then check the slot, the quote, the consent version and patient overlap. Two requests for
 * the same or overlapping time are serialized by the doctor lock, so the second one sees
 * the first booking and gets SLOT_UNAVAILABLE.
 *
 * Prepaid booking (22 Dec 2026): a patient's own booking with a fee is created as `awaiting_payment`. It holds the
 * slot for `payment.hold_minutes` while the patient pays online (Services\Payments\OnlinePayments); only a paid
 * booking reaches the doctor as a request. Free consultations and staff bookings become requests at once.
 * A request (`pending_confirmation`) has no expiry: it waits for the doctor's answer.
 */
class BookAppointment
{
    public function __construct(
        private GenerateSlots $slots,
        private DoctorAvailability $availability,
        private AppointmentEvents $events,
        private OnlinePayments $payments,
    ) {}

    /** @param array<string, mixed> $in validated BookAppointmentRequest data */
    public function handle(User $actor, array $in, ?string $ip = null): Appointment
    {
        $assisted = array_key_exists('patient_id', $in) && $in['patient_id'] !== null;
        if (! $actor->hasPermission($assisted ? Permission::AppointmentsBookForPatient : Permission::AppointmentsBookSelf)) {
            throw new ApiException(403, 'FORBIDDEN', 'You are not allowed to make this booking.');
        }
        if (! $assisted && $actor->requiresEmailVerification() && ! $actor->hasVerifiedEmail()) {
            throw new ApiException(403, 'EMAIL_NOT_VERIFIED', 'Verify your email address before booking.');
        }
        $patientId = $assisted ? (int) $in['patient_id'] : PatientProfile::where('user_id', $actor->id)->value('id');
        if (! $patientId) {
            throw new ApiException(409, 'PATIENT_PROFILE_REQUIRED', 'Your patient profile is missing. Please contact the clinic.');
        }
        $start = CarbonImmutable::parse($in['starts_at'])->utc();

        return DB::transaction(function () use ($actor, $in, $assisted, $patientId, $start, $ip) {
            // Lock order: doctor → room → clinic → patient (Phase 4 §7). Users rows are re-read, not locked (D-25).
            $doctor = DoctorProfile::whereKey($in['doctor_id'])->lockForUpdate()->first();
            if (! $doctor) {
                throw ValidationException::withMessages(['doctor_id' => 'Select an available doctor.']);
            }
            $inClinic = $in['mode'] === ConsultationMode::InClinic->value;
            $room = $inClinic && $doctor->consultation_room_id ? ConsultationRoom::whereKey($doctor->consultation_room_id)->lockForUpdate()->first() : null;
            // Phase 9: the clinic that is this room, so a rental writer and this booking serialize (doctor → room → clinic → patient).
            ClinicLock::lockLinked($room?->id);
            $patient = PatientProfile::with('user')->whereKey($patientId)->lockForUpdate()->first();
            if (! $patient) {
                throw ValidationException::withMessages(['patient_id' => 'Select a patient.']);
            }
            $now = CarbonImmutable::now();

            $this->availability->assertBookable($doctor);
            $this->assertPatientEligible($patient);
            if ($patient->user_id !== null && $patient->user_id === $doctor->user_id) {
                throw new ApiException(422, 'SELF_BOOKING', 'A doctor cannot book a consultation with themselves.');
            }

            $slot = $this->slots->find($doctor, $start, $in['mode']);
            if (! $slot) {
                throw new ApiException(409, 'SLOT_UNAVAILABLE', 'This time is no longer available. Please choose another slot.');
            }
            $service = $slot['service'];
            if ((int) $service->fee_minor !== (int) $in['quoted_fee_minor'] || (int) $service->duration_minutes !== (int) $in['quoted_duration_minutes']) {
                throw new ApiException(409, 'QUOTE_CHANGED', 'The fee or duration has changed. Please review the new details.', details: [
                    'fee_minor' => (int) $service->fee_minor, 'duration_minutes' => (int) $service->duration_minutes,
                ]);
            }
            $consentVersion = Settings::get('legal.booking_terms_version');
            if ($in['consent_version'] !== $consentVersion) {
                throw new ApiException(409, 'CONSENT_OUTDATED', 'The booking terms have changed. Please review them again.', details: ['consent_version' => $consentVersion]);
            }
            // FR-APT-021: one patient, one place at a time, with any doctor.
            if (Appointment::holding($now)->where('patient_id', $patient->id)->overlapping($slot['start'], $slot['end'])->exists()) {
                throw new ApiException(409, 'PATIENT_OVERLAP', 'This patient already has an appointment at this time.');
            }
            $prepaid = $this->payments->required($assisted, (int) $service->fee_minor);
            if ($prepaid) {
                if (! $this->payments->available()) {
                    throw new ApiException(503, 'PAYMENTS_UNAVAILABLE', 'Online payment is not available right now, so bookings cannot be made. Please try again later or call the clinic.');
                }
                $open = Appointment::where('patient_id', $patient->id)->where('status', AppointmentStatus::AwaitingPayment->value)->where('expires_at', '>', $now)->count();
                if ($open >= OnlinePayments::MAX_OPEN_HOLDS) {
                    throw new ApiException(409, 'TOO_MANY_UNPAID_BOOKINGS', 'You have unpaid bookings waiting. Pay for one or cancel it before booking another.');
                }
            }

            $appointment = Appointment::create([
                'reference' => ReferenceCode::appointment(),
                'doctor_id' => $doctor->id,
                'patient_id' => $patient->id,
                'consultation_room_id' => $room?->id,
                'mode' => $in['mode'],
                'starts_at' => $slot['start']->utc(),
                'ends_at' => $slot['end']->utc(),
                'duration_minutes' => (int) $service->duration_minutes,
                'fee_minor' => (int) $service->fee_minor,
                'location_snapshot' => $room?->name,
                // Prepaid: the slot is held until the end of the payment window (never past the start).
                // Otherwise the request goes straight to the doctor and does not expire.
                'status' => $prepaid ? AppointmentStatus::AwaitingPayment : AppointmentStatus::PendingConfirmation,
                'expires_at' => $prepaid ? $now->addMinutes((int) Settings::get('payment.hold_minutes'))->min($slot['start']->utc()) : null,
                'requested_at' => $prepaid ? null : $now,
                'source' => $assisted ? ($actor->isAdmin() ? AppointmentSource::Admin : AppointmentSource::Reception) : AppointmentSource::Patient,
                'created_by' => $actor->id,
                'consent_version' => $consentVersion,
                'consent_at' => $now,
                'reason_for_visit' => $assisted ? null : ($in['reason_for_visit'] ?? null),
            ]);
            Consent::create([
                'user_id' => $patient->user_id,
                'patient_profile_id' => $patient->id,
                'purpose' => ConsentPurpose::BookingTerms,
                'version' => $consentVersion,
                'accepted_at' => $now,
                'actor_id' => $assisted ? $actor->id : null,
                'ip_address' => $ip,
            ]);
            $appointment->setRelation('doctor', $doctor)->setRelation('patient', $patient);
            // 'checkout_started' is history only: the doctor hears about the booking once it is paid ('requested').
            $this->events->record($appointment, $prepaid ? 'checkout_started' : 'created', null, $actor);

            if ($assisted && ($in['confirm'] ?? false)) {
                $this->availability->assertActive($doctor);
                $appointment->status = AppointmentStatus::Confirmed;
                $appointment->expires_at = null;
                $appointment->save();
                $this->events->record($appointment, 'confirmed', AppointmentStatus::PendingConfirmation, $actor);
            }

            return $appointment;
        });
    }

    private function assertPatientEligible(PatientProfile $patient): void
    {
        if ($patient->user && ! $patient->user->isActive()) {
            throw new ApiException(409, 'PATIENT_INACTIVE', 'This patient account is not active.');
        }
        // Adults only until a guardian process is approved (D02-16, R-15).
        $adult = Consent::where('patient_profile_id', $patient->id)->where('purpose', ConsentPurpose::AdultDeclaration->value)->exists();
        if (! $adult) {
            throw new ApiException(409, 'ADULT_DECLARATION_REQUIRED', 'Bookings are available for adult patients only.');
        }
    }
}
