<?php

namespace App\Services\Appointments;

use App\Enums\AppointmentStatus;
use App\Enums\RescheduleStatus;
use App\Models\Appointment;
use App\Models\DoctorProfile;
use App\Models\RescheduleRequest;
use App\Support\Transaction;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Housekeeping for time-based states. Correctness never depends on it: reads and writes
 * already treat `now >= expires_at` as expired (RULE-APT-03). This job makes the stored
 * status match, writes the history, and prunes old keys.
 *
 * Only unpaid holds (`awaiting_payment`) expire (22 Dec 2026). A request waiting for the doctor never does.
 * A hold is closed here only after `uhc.payment_late_grace_minutes`, so a payment the bank confirms a little
 * late can still book the slot if it is free (OnlinePayments::finalize); the slot itself is free from `expires_at`.
 *
 * Each doctor is processed in its own short transaction under the doctor lock, the same
 * lock a payment or confirmation takes, so expiry and payment never both win.
 */
class ExpireBookings
{
    public function __construct(private AppointmentEvents $events) {}

    /** @return array{appointments: int, reschedules: int, idempotency_keys: int} */
    public function run(): array
    {
        $now = CarbonImmutable::now();
        $closeBefore = $now->subMinutes((int) config('uhc.payment_late_grace_minutes', 60));
        $expired = 0;
        $doctorIds = Appointment::where('status', AppointmentStatus::AwaitingPayment->value)->where('expires_at', '<=', $closeBefore)->distinct()->pluck('doctor_id');
        foreach ($doctorIds as $doctorId) {
            $expired += Transaction::run(function () use ($doctorId, $closeBefore) {
                $doctor = DoctorProfile::whereKey($doctorId)->lockForUpdate()->firstOrFail();
                $rows = Appointment::with('patient')->where('doctor_id', $doctorId)
                    ->where('status', AppointmentStatus::AwaitingPayment->value)->where('expires_at', '<=', $closeBefore)
                    ->lockForUpdate()->get();
                foreach ($rows as $a) {
                    $a->setRelation('doctor', $doctor);
                    $a->status = AppointmentStatus::Expired;
                    $a->status_reason = 'Payment was not completed in time.';
                    $a->save();
                    // History only: the doctor never saw this unpaid hold, and the patient left the payment.
                    $this->events->record($a, 'payment_window_expired', AppointmentStatus::AwaitingPayment, null);
                }

                return $rows->count();
            });
        }

        $requests = 0;
        $doctorIds = RescheduleRequest::where('reschedule_requests.status', RescheduleStatus::Pending->value)->where('reschedule_requests.expires_at', '<=', $now)
            ->join('appointments', 'appointments.id', '=', 'reschedule_requests.appointment_id')->distinct()->pluck('appointments.doctor_id');
        foreach ($doctorIds as $doctorId) {
            $requests += Transaction::run(function () use ($doctorId, $now) {
                DoctorProfile::whereKey($doctorId)->lockForUpdate()->firstOrFail();

                return RescheduleRequest::where('status', RescheduleStatus::Pending->value)->where('expires_at', '<=', $now)
                    ->whereIn('appointment_id', Appointment::where('doctor_id', $doctorId)->select('id'))
                    ->update(['status' => RescheduleStatus::Expired->value, 'resolved_at' => $now, 'updated_at' => $now]);
            });
        }

        $keys = DB::table('idempotency_keys')->where('expires_at', '<=', $now)->limit(5000)->delete();

        return ['appointments' => $expired, 'reschedules' => $requests, 'idempotency_keys' => $keys];
    }
}
