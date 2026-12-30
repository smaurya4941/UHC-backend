<?php

namespace App\Services\Doctors;

use App\Enums\ConsultationMode;
use App\Models\Appointment;
use App\Models\DoctorProfile;
use App\Models\DoctorService;
use App\Services\Rentals\ClinicConflicts;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Bookable slots for one doctor, date (Asia/Kolkata) and mode (FR-SCH-005…008).
 *
 * One source of truth for both callers:
 *  - the public slot reader (advisory, never a reservation), and
 *  - booking / reschedule approval, which call find() INSIDE the doctor row lock,
 *    so the answer cannot change before the write commits (FR-SCH-010).
 *
 * A slot is offered when it fits entirely inside an interval that allows the mode,
 * starts at least booking.min_lead_minutes from now, lies inside the booking window,
 * and does not overlap a holding appointment of the doctor (either mode) or, for
 * in-clinic, of the doctor's room, nor a rental commitment, maintenance block or
 * inactive state of the clinic that is that room (Phase 9, ClinicConflicts).
 */
class GenerateSlots
{
    /** @return list<array<string, mixed>> the public slot list for the API */
    public function forDate(DoctorProfile $doctor, string $date, string $mode): array
    {
        return array_map(fn (array $slot) => [
            'start' => $slot['start']->utc()->toIso8601String(),
            'end' => $slot['end']->utc()->toIso8601String(),
            'fee_minor' => (int) $slot['service']->fee_minor,
            'duration_minutes' => (int) $slot['service']->duration_minutes,
            'mode' => $mode,
            'allowed_actions' => ['book'],
            'blocked_reason' => null,
        ], $this->available($doctor, $date, $mode));
    }

    /**
     * Free-slot count per local date, from today through the booking window (advisory, for the date strip).
     *
     * @return list<array{date: string, free: int}>
     */
    public function summary(DoctorProfile $doctor, string $mode): array
    {
        $today = CarbonImmutable::now(config('uhc.business_timezone'))->startOfDay();
        $days = [];
        for ($i = 0; $i < (int) Settings::get('booking.advance_days'); $i++) {
            $date = $today->addDays($i)->toDateString();
            $days[] = ['date' => $date, 'free' => count($this->available($doctor, $date, $mode))];
        }

        return $days;
    }

    /**
     * The earliest bookable slot across both modes within the advance window, or null.
     * Used by the public doctor cards ("Next: today 4:30 pm"); the booking itself still revalidates.
     *
     * @return array{start: string, mode: string}|null
     */
    public function next(DoctorProfile $doctor): ?array
    {
        $today = CarbonImmutable::now(config('uhc.business_timezone'))->startOfDay();
        $advance = (int) Settings::get('booking.advance_days');

        for ($i = 0; $i < $advance; $i++) {
            $date = $today->addDays($i)->toDateString();
            $best = null;
            foreach (['online', 'in_clinic'] as $mode) {
                foreach ($this->available($doctor, $date, $mode) as $slot) {
                    if ($best === null || $slot['start']->lt($best['start'])) {
                        $best = ['start' => $slot['start'], 'mode' => $mode];
                    }
                }
            }
            if ($best !== null) {
                return ['start' => $best['start']->utc()->toIso8601String(), 'mode' => $best['mode']];
            }
        }

        return null;
    }

    /**
     * The earliest free slot on one local date, or null (advisory, for the directory's date/time filter).
     *
     * @param  string|null  $mode  one mode only, or null for either
     * @param  string|null  $part  morning (before 12:00), afternoon (12:00 to 17:00) or evening (from 17:00), or null for any time
     * @return array{start: string, mode: string}|null
     */
    public function firstOn(DoctorProfile $doctor, string $date, ?string $mode = null, ?string $part = null): ?array
    {
        [$from, $to] = match ($part) {
            'morning' => [0, 12],
            'afternoon' => [12, 17],
            'evening' => [17, 24],
            default => [0, 24],
        };
        $best = null;
        foreach ($mode ? [$mode] : ['online', 'in_clinic'] as $m) {
            foreach ($this->available($doctor, $date, $m) as $slot) {
                if ($slot['start']->hour >= $from && $slot['start']->hour < $to && ($best === null || $slot['start']->lt($best['start']))) {
                    $best = ['start' => $slot['start'], 'mode' => $m];
                }
            }
        }

        return $best === null ? null : ['start' => $best['start']->utc()->toIso8601String(), 'mode' => $best['mode']];
    }

    /**
     * The available slot that starts exactly at $start, or null.
     *
     * @param  int|null  $duration  keep this length instead of the service's current one (reschedules)
     * @param  int|null  $ignoreAppointmentId  the appointment being moved, so it does not block itself
     * @return array{start: CarbonImmutable, end: CarbonImmutable, service: DoctorService}|null
     */
    public function find(DoctorProfile $doctor, CarbonInterface $start, string $mode, ?int $duration = null, ?int $ignoreAppointmentId = null): ?array
    {
        $local = CarbonImmutable::instance($start)->setTimezone(config('uhc.business_timezone'));

        foreach ($this->available($doctor, $local->toDateString(), $mode, $duration, $ignoreAppointmentId) as $slot) {
            if ($slot['start']->equalTo($local)) {
                return $slot;
            }
        }

        return null;
    }

    /** @return list<array{start: CarbonImmutable, end: CarbonImmutable, service: DoctorService}> */
    public function available(DoctorProfile $doctor, string $date, string $mode, ?int $duration = null, ?int $ignoreAppointmentId = null): array
    {
        $zone = config('uhc.business_timezone');
        $day = CarbonImmutable::parse($date, $zone)->startOfDay();
        $now = CarbonImmutable::now($zone);
        $earliest = $now->addMinutes(Settings::get('booking.min_lead_minutes'));
        if ($day->lt($now->startOfDay()) || $day->gte($now->startOfDay()->addDays(Settings::get('booking.advance_days')))) {
            return [];
        }
        $service = $doctor->services()->where(['mode' => $mode, 'enabled' => true])->first();
        $inClinic = $mode === ConsultationMode::InClinic->value;
        if (! $service || ($inClinic && ! $doctor->room?->active)) {
            return [];
        }
        $step = $duration ?? (int) $service->duration_minutes;
        $exception = $doctor->exceptions()->where('local_date', $date)->first();
        $intervals = $exception ? DB::table('exception_intervals')->where('exception_id', $exception->id) : $doctor->weekly()->where('weekday', $day->isoWeekday());
        $busy = $this->commitments($doctor, $day, $inClinic, $ignoreAppointmentId)->toBase();
        if ($inClinic && $doctor->consultation_room_id) {
            // Rentals, reservations, maintenance and an inactive clinic block the room too (one shared checker).
            $busy = $busy->concat(app(ClinicConflicts::class)->roomBusyRanges($doctor->consultation_room_id, $day->utc(), $day->addDay()->utc(), $doctor->user_id));
        }

        $slots = [];
        foreach ($intervals->where('allows_'.$mode, true)->orderBy('starts_at')->get() as $interval) {
            $start = $day->setTimeFromTimeString($interval->starts_at);
            $end = $interval->ends_at === '24:00:00' ? $day->addDay() : $day->setTimeFromTimeString($interval->ends_at);
            while (($next = $start->addMinutes($step))->lte($end)) {
                if ($start->gte($earliest) && ! $busy->contains(fn ($a) => $a->starts_at->lt($next) && $a->ends_at->gt($start))) {
                    $slots[] = ['start' => $start, 'end' => $next, 'service' => $service];
                }
                $start = $next;
            }
        }

        return $slots;
    }

    /** Holding appointments on this local day: the doctor's own, plus other doctors' in the same room. */
    private function commitments(DoctorProfile $doctor, CarbonImmutable $day, bool $inClinic, ?int $ignore): Collection
    {
        return Appointment::query()
            ->holding()
            ->overlapping($day->utc(), $day->addDay()->utc())
            ->where(fn ($q) => $q->where('doctor_id', $doctor->id)
                ->when($inClinic, fn ($q) => $q->orWhere(fn ($q) => $q->where('mode', ConsultationMode::InClinic->value)->where('consultation_room_id', $doctor->consultation_room_id))))
            ->when($ignore, fn ($q) => $q->whereKeyNot($ignore))
            ->get(['id', 'starts_at', 'ends_at']);
    }
}
