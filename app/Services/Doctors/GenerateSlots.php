<?php

namespace App\Services\Doctors;

use App\Models\DoctorProfile;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class GenerateSlots
{
    public function forDate(DoctorProfile $doctor, string $date, string $mode): array
    {
        $zone = config('uhc.business_timezone');
        $day = CarbonImmutable::parse($date, $zone)->startOfDay();
        $now = CarbonImmutable::now($zone);
        $earliest = $now->addMinutes(Settings::get('booking.min_lead_minutes'));
        if ($day->lt($now->startOfDay()) || $day->gte($now->startOfDay()->addDays(Settings::get('booking.advance_days')))) {
            return [];
        }
        $service = $doctor->services()->where(['mode' => $mode, 'enabled' => true])->first();
        if (! $service || ($mode === 'in_clinic' && ! $doctor->room?->active)) {
            return [];
        }
        $exception = $doctor->exceptions()->where('local_date', $date)->first();
        $intervals = $exception ? DB::table('exception_intervals')->where('exception_id', $exception->id) : $doctor->weekly()->where('weekday', $day->isoWeekday());
        $slots = [];
        foreach ($intervals->where('allows_'.$mode, true)->orderBy('starts_at')->get() as $interval) {
            $start = $day->setTimeFromTimeString($interval->starts_at);
            $end = $day->setTimeFromTimeString($interval->ends_at);
            while (($next = $start->addMinutes($service->duration_minutes))->lte($end)) {
                if ($start->gte($earliest)) {
                    $slots[] = ['start' => $start->utc()->toIso8601String(), 'end' => $next->utc()->toIso8601String(), 'fee_minor' => (int) $service->fee_minor, 'mode' => $mode, 'allowed_actions' => [], 'blocked_reason' => 'BOOKING_PENDING'];
                }
                $start = $next;
            }
        }

        return $slots;
    }
}
