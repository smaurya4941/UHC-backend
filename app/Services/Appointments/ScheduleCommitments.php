<?php

namespace App\Services\Appointments;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\DoctorProfile;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Links schedules to existing bookings.
 *
 * - conflicts(): future pending/confirmed appointments that no longer fit the doctor's
 *   schedule. A schedule edit that creates any is rejected (FR-SCH-009, D02-26);
 *   nothing is ever cancelled automatically.
 * - reviewList(): future appointments of a doctor who can no longer take bookings
 *   (unpublished, revoked, deactivated) for staff to reconcile (FR-DOC-013).
 *
 * Call conflicts() inside the doctor row lock, after the schedule change.
 */
class ScheduleCommitments
{
    /** @return list<array{reference: string, starts_at: string, mode: string}> */
    public function conflicts(DoctorProfile $doctor): array
    {
        $zone = config('uhc.business_timezone');
        $upcoming = $this->upcoming($doctor)->where('status', '!=', AppointmentStatus::InProgress->value)->get();
        if ($upcoming->isEmpty()) {
            return [];
        }
        $weekly = $doctor->weekly()->get()->groupBy('weekday');
        $exceptions = $doctor->exceptions()->get()->keyBy(fn ($e) => substr((string) $e->local_date, 0, 10));
        $exceptionIntervals = DB::table('exception_intervals')->whereIn('exception_id', $exceptions->pluck('id'))->get()->groupBy('exception_id');

        $conflicts = [];
        foreach ($upcoming as $a) {
            $start = CarbonImmutable::instance($a->starts_at)->setTimezone($zone);
            $date = $start->toDateString();
            $intervals = $exceptions->has($date)
                ? ($exceptionIntervals[$exceptions[$date]->id] ?? collect())
                : ($weekly[$start->isoWeekday()] ?? collect());
            $from = $start->hour * 60 + $start->minute;
            $to = $from + (int) $start->diffInMinutes(CarbonImmutable::instance($a->ends_at), true);
            $fits = $intervals->contains(fn ($i) => (bool) $i->{'allows_'.$a->mode}
                && self::minutes($i->starts_at) <= $from && self::minutes($i->ends_at) >= $to);
            if (! $fits) {
                $conflicts[] = ['reference' => $a->reference, 'starts_at' => $a->starts_at->toIso8601String(), 'mode' => $a->mode];
            }
        }

        return $conflicts;
    }

    /** @return Collection<int, array<string, string>> */
    public function reviewList(DoctorProfile $doctor): Collection
    {
        if (DoctorProfile::visible()->whereKey($doctor->id)->exists()) {
            return collect();
        }

        return $this->upcoming($doctor)->get()->map(fn (Appointment $a) => [
            'reference' => $a->reference,
            'starts_at' => $a->starts_at->toIso8601String(),
            'mode' => $a->mode,
            'status' => $a->effectiveStatus()->value,
        ]);
    }

    private function upcoming(DoctorProfile $doctor)
    {
        return Appointment::holding()->where('doctor_id', $doctor->id)->where('ends_at', '>', now())->orderBy('starts_at')->orderBy('id');
    }

    private static function minutes(string $time): int
    {
        [$h, $m] = array_map('intval', explode(':', $time));

        return $h * 60 + $m;
    }
}
