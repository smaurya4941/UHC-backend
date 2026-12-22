<?php

namespace App\Policies;

use App\Enums\AppointmentStatus;
use App\Enums\ConsultationMode;
use App\Enums\PaymentStatus;
use App\Enums\Permission;
use App\Enums\RescheduleStatus;
use App\Models\Appointment;
use App\Models\RescheduleRequest;
use App\Models\User;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Record-level rules for appointments (Phase 2 §3.2 steps 2–3, FRD §6.4–6.5).
 *
 * block() returns null when the action is allowed, otherwise an error code:
 * FORBIDDEN (403) or a 409 business code. Services call it INSIDE the doctor lock
 * with the locked row; resources call it to fill allowed_actions/blocked_reason.
 *
 * Who is who, per appointment:
 *  - owner:  the patient's own account (appointments.view_own)
 *  - doctor: the assigned doctor (appointments.handle_assigned); clinical actions are theirs alone
 *  - staff:  reception/admin (appointments.manage); never clinical content (RULE-SEC-02)
 */
class AppointmentPolicy
{
    public const ACTIONS = ['confirm', 'reject', 'cancel', 'check_in', 'start', 'complete', 'no_show', 'reschedule',
        // Phase 8
        'set_meeting_link', 'extend_meeting_link', 'upload_prescription', 'record_payment', 'reverse_payment', 'refund_payment',
        // Prepaid booking (22 Dec 2026): the patient pays the held slot online.
        'pay'];

    public const REQUEST_ACTIONS = ['approve', 'reject', 'withdraw'];

    private const MESSAGES = [
        'FORBIDDEN' => 'You are not allowed to do this for this appointment.',
        'INVALID_TRANSITION' => 'This appointment can no longer be changed this way.',
        'BOOKING_EXPIRED' => 'The time to pay for this booking has ended and the slot was released. Please book a new slot.',
        'PAYMENT_PENDING' => 'This booking is waiting for the patient\'s online payment.',
        'ONLINE_PAYMENT_LOCKED' => 'Online payments cannot be reversed or refunded here yet. Use the Razorpay dashboard, then contact the patient.',
        'CANCELLATION_CUTOFF' => 'Appointments can be cancelled online only until the cutoff before the start. Please contact the clinic.',
        'RESCHEDULE_CUTOFF' => 'It is too close to the appointment to request a new time.',
        'RESCHEDULE_LIMIT' => 'This appointment has reached the reschedule limit.',
        'RESCHEDULE_PENDING' => 'A reschedule request is already waiting for approval.',
        'RESCHEDULE_EXPIRED' => 'This reschedule request has expired.',
        'ALREADY_CHECKED_IN' => 'The patient has already checked in.',
        'CHECK_IN_NOT_OPEN' => 'Check-in is available on the day of the appointment.',
        'NOT_IN_CLINIC' => 'Check-in is only for in-clinic visits. Online attendance is recorded when the doctor starts.',
        'CHECK_IN_REQUIRED' => 'Record the patient check-in before starting an in-clinic consultation.',
        'TOO_EARLY' => 'The consultation cannot be started yet.',
        'START_WINDOW_CLOSED' => 'The day of this appointment has passed.',
        'NO_SHOW_TOO_EARLY' => 'A no-show can be recorded only after the grace period.',
        'CONSULTATION_IN_PROGRESS' => 'Finish the current consultation first.',
        'NOT_ONLINE' => 'Only online consultations have a meeting link.',
        'NO_MEETING_LINK' => 'Set the meeting link first.',
        'PAYMENT_NOT_REQUIRED' => 'This consultation has no fee, so no payment is recorded.',
        'PAYMENT_ALREADY_RECORDED' => 'A payment is already recorded for this appointment.',
        'PAYMENT_NOT_PAID' => 'There is no current payment to correct.',
    ];

    public static function message(string $code): string
    {
        return self::MESSAGES[$code] ?? 'This action is unavailable.';
    }

    public static function status(string $code): int
    {
        return $code === 'FORBIDDEN' ? 403 : 409;
    }

    public function isOwner(User $u, Appointment $a): bool
    {
        return $a->patient->user_id !== null && $a->patient->user_id === $u->id && $u->hasPermission(Permission::AppointmentsViewOwn);
    }

    public function isAssignedDoctor(User $u, Appointment $a): bool
    {
        return $a->doctor->user_id === $u->id && $u->hasPermission(Permission::AppointmentsHandleAssigned);
    }

    public function isStaff(User $u): bool
    {
        return $u->hasPermission(Permission::AppointmentsManage);
    }

    /** Unrelated users get 404 from the controller, so existence never leaks. */
    public function canView(User $u, Appointment $a): bool
    {
        // A doctor sees a booking only once it reached them as a request (paid, or no payment needed).
        return $this->isStaff($u) || $this->isOwner($u, $a) || ($this->isAssignedDoctor($u, $a) && $a->wasRequested());
    }

    /** Reason-for-visit is clinical: patient and assigned doctor only (FR-APT-023). */
    public function canSeeClinical(User $u, Appointment $a): bool
    {
        return $this->isOwner($u, $a) || $this->isAssignedDoctor($u, $a);
    }

    public function block(User $u, Appointment $a, string $action, ?CarbonInterface $now = null): ?string
    {
        $now = CarbonImmutable::instance($now ?? now());
        $owner = $this->isOwner($u, $a);
        $doctor = $this->isAssignedDoctor($u, $a);
        $staff = $this->isStaff($u);
        if (! $owner && ! $doctor && ! $staff) {
            return 'FORBIDDEN';
        }
        $status = $a->status;
        $expired = $a->isExpired($now);

        switch ($action) {
            case 'confirm':
            case 'reject':
                if (! $doctor && ! $staff) {
                    return 'FORBIDDEN';
                }
                if ($status === AppointmentStatus::AwaitingPayment) {
                    return $expired ? 'BOOKING_EXPIRED' : 'PAYMENT_PENDING';
                }

                // A request never expires: the doctor may accept or decline it at any time (22 Dec 2026).
                return $status === AppointmentStatus::PendingConfirmation ? null : 'INVALID_TRANSITION';

            case 'cancel':
                if ($expired) {
                    return 'BOOKING_EXPIRED';
                }

                return match ($status) {
                    // An unpaid hold: the patient (or staff) may release it before paying.
                    AppointmentStatus::AwaitingPayment => ($owner || $staff) ? null : 'FORBIDDEN',
                    // Pending: the patient may cancel any time while the doctor has not answered (R-18).
                    AppointmentStatus::PendingConfirmation => null,
                    AppointmentStatus::Confirmed => ($doctor || $staff || $now->lt($this->cutoff($a))) ? null : 'CANCELLATION_CUTOFF',
                    // Exceptional abort of a running consultation: the assigned doctor only.
                    AppointmentStatus::InProgress => $doctor ? null : 'INVALID_TRANSITION',
                    default => 'INVALID_TRANSITION',
                };

            case 'check_in':
                if (! $doctor && ! $staff) {
                    return 'FORBIDDEN';
                }
                // D02-19: an online visit has no arrival; attendance is recorded by the start.
                if ($a->mode !== ConsultationMode::InClinic->value) {
                    return 'NOT_IN_CLINIC';
                }
                if ($status !== AppointmentStatus::Confirmed) {
                    return 'INVALID_TRANSITION';
                }
                if ($a->checked_in_at) {
                    return 'ALREADY_CHECKED_IN';
                }

                return $this->localDate($now) === $this->localDate($a->starts_at) ? null : 'CHECK_IN_NOT_OPEN';

            case 'start':
                if (! $doctor) {
                    return 'FORBIDDEN';
                }
                if ($status !== AppointmentStatus::Confirmed) {
                    return 'INVALID_TRANSITION';
                }
                if ($now->lt($a->starts_at->copy()->subMinutes(Settings::get('booking.join_window_minutes')))) {
                    return 'TOO_EARLY';
                }
                if ($this->localDate($now) !== $this->localDate($a->starts_at)) {
                    return 'START_WINDOW_CLOSED';
                }
                // In-clinic start needs a recorded check-in; online start records attendance itself (D02-19).
                if ($a->mode === ConsultationMode::InClinic->value && ! $a->checked_in_at) {
                    return 'CHECK_IN_REQUIRED';
                }

                return Appointment::where('doctor_id', $a->doctor_id)->where('status', AppointmentStatus::InProgress->value)->whereKeyNot($a->id)->exists()
                    ? 'CONSULTATION_IN_PROGRESS' : null;

            case 'complete':
                if (! $doctor) {
                    return 'FORBIDDEN';
                }

                return $status === AppointmentStatus::InProgress ? null : 'INVALID_TRANSITION';

            case 'no_show':
                if (! $doctor && ! $staff) {
                    return 'FORBIDDEN';
                }
                if ($status !== AppointmentStatus::Confirmed) {
                    return 'INVALID_TRANSITION';
                }
                if ($a->checked_in_at) {
                    return 'ALREADY_CHECKED_IN';
                }

                return $now->gte($a->starts_at->copy()->addMinutes(Settings::get('booking.no_show_grace_minutes'))) ? null : 'NO_SHOW_TOO_EARLY';

            case 'reschedule':
                if (! $owner && ! $staff) {
                    return 'FORBIDDEN';
                }
                if ($status !== AppointmentStatus::Confirmed) {
                    return 'INVALID_TRANSITION';
                }
                if ($now->gte($staff ? $a->starts_at : $this->cutoff($a))) {
                    return 'RESCHEDULE_CUTOFF';
                }
                if ($a->reschedule_count >= Settings::get('booking.max_reschedules')) {
                    return 'RESCHEDULE_LIMIT';
                }

                return $a->rescheduleRequests()->where('status', RescheduleStatus::Pending->value)->where('expires_at', '>', $now)->exists()
                    ? 'RESCHEDULE_PENDING' : null;

            case 'set_meeting_link':
            case 'extend_meeting_link':
                if (! $doctor) {
                    return 'FORBIDDEN';
                }
                if (! in_array($status, [AppointmentStatus::Confirmed, AppointmentStatus::InProgress], true)) {
                    return 'INVALID_TRANSITION';
                }
                if ($a->mode !== ConsultationMode::Online->value) {
                    return 'NOT_ONLINE';
                }
                if ($action === 'extend_meeting_link') {
                    $a->loadMissing('meetingLink');

                    return $a->meetingLink?->isUsable() ? null : 'NO_MEETING_LINK';
                }

                return null;

            case 'upload_prescription':
                if (! $doctor) {
                    return 'FORBIDDEN';
                }

                return in_array($status, [AppointmentStatus::InProgress, AppointmentStatus::Completed], true) ? null : 'INVALID_TRANSITION';

            case 'record_payment':
                if (! $u->hasPermission(Permission::PaymentsRecord)) {
                    return 'FORBIDDEN';
                }
                if ($a->fee_minor <= 0) {
                    return 'PAYMENT_NOT_REQUIRED';
                }
                if (! in_array($status, [AppointmentStatus::Confirmed, AppointmentStatus::InProgress, AppointmentStatus::Completed, AppointmentStatus::NoShow], true)) {
                    return 'INVALID_TRANSITION';
                }

                return $a->paymentStatus() === PaymentStatus::Paid ? 'PAYMENT_ALREADY_RECORDED' : null;

            case 'reverse_payment':
            case 'refund_payment':
                if (! $u->hasPermission(Permission::PaymentsCorrect)) {
                    return 'FORBIDDEN';
                }
                if ($a->paymentStatus() !== PaymentStatus::Paid) {
                    return 'PAYMENT_NOT_PAID';
                }

                // No refund module yet (owner decision): an online payment is never changed by hand here.
                return $a->currentReceipt()?->isOnline() ? 'ONLINE_PAYMENT_LOCKED' : null;

            case 'pay':
                if (! $owner) {
                    return 'FORBIDDEN';
                }
                if ($status !== AppointmentStatus::AwaitingPayment) {
                    return $a->paymentStatus() === PaymentStatus::Paid ? 'PAYMENT_ALREADY_RECORDED' : 'INVALID_TRANSITION';
                }

                return $expired ? 'BOOKING_EXPIRED' : null;
        }

        return 'FORBIDDEN';
    }

    public function requestBlock(User $u, RescheduleRequest $r, string $action, ?CarbonInterface $now = null): ?string
    {
        $now = CarbonImmutable::instance($now ?? now());
        $a = $r->appointment;
        $allowed = match ($action) {
            'approve', 'reject' => $this->isAssignedDoctor($u, $a) || $this->isStaff($u),
            'withdraw' => $r->requested_by === $u->id || $this->isOwner($u, $a),
            default => false,
        };
        if (! $allowed) {
            return 'FORBIDDEN';
        }
        $status = $r->effectiveStatus($now);
        if ($status === RescheduleStatus::Expired && $r->status === RescheduleStatus::Pending) {
            return 'RESCHEDULE_EXPIRED';
        }

        return $status === RescheduleStatus::Pending && $a->status === AppointmentStatus::Confirmed ? null : 'INVALID_TRANSITION';
    }

    /**
     * Fill allowed_actions / blocked_reason for a resource. FORBIDDEN actions are left out
     * entirely: the UI shows a button only for something this person could ever do here.
     *
     * @param  list<string>  $actions
     * @return array{0: list<string>, 1: array<string, string>}
     */
    public static function summarize(array $actions, callable $block): array
    {
        $allowed = [];
        $blocked = [];
        foreach ($actions as $action) {
            $code = $block($action);
            if ($code === null) {
                $allowed[] = $action;
            } elseif ($code !== 'FORBIDDEN') {
                $blocked[$action] = $code;
            }
        }

        return [$allowed, $blocked];
    }

    private function cutoff(Appointment $a): CarbonInterface
    {
        return $a->starts_at->copy()->subHours(Settings::get('booking.cancel_cutoff_hours'));
    }

    private function localDate(CarbonInterface $t): string
    {
        return CarbonImmutable::instance($t)->setTimezone(config('uhc.business_timezone'))->toDateString();
    }
}
