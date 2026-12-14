<?php

namespace App\Services\Rentals;

use App\Enums\ClinicStatus;
use App\Exceptions\ApiException;
use App\Models\Appointment;
use App\Models\Clinic;
use App\Models\ClinicAllocation;
use App\Models\ClinicBlock;
use App\Models\ClinicReservation;
use App\Models\DoctorProfile;
use App\Models\Tenant;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * THE shared commitment checker for a physical clinic. Rental writers call assertFree();
 * appointment slot generation calls roomBusyRanges(). One definition of "what blocks a room":
 *
 *   - an active reservation that has not expired (expiry is compared by time, never by the scheduler),
 *   - any allocation that is not cancelled, for its effective period [starts_on, effective_end ?? ends_on),
 *   - an unreleased maintenance block,
 *   - a holding in-clinic appointment in the linked consultation room,
 *   - a clinic or building that is not active.
 *
 * Dates are local calendar dates, half-open: [start, end). Overlap: existing.start < end AND existing.end > start.
 * Appointments are UTC instants, so a rental date is converted at local midnight (Asia/Kolkata) before comparing.
 *
 * Call inside ClinicLock::run (or after ClinicLock::lockLinked) so the answer cannot change before commit.
 * A tenancy never authorizes consultations (RULE-RENT-11); the only compatible appointment is one by the
 * tenant's own linked, verified doctor account in that room (an approved location, set separately).
 */
class ClinicConflicts
{
    /**
     * Blocking commitments of a clinic in [from, to), as rows with type, starts_on and ends_on.
     *
     * @return Collection<int, array{type: string, starts_on: string, ends_on: string, id: int, tenant_user_id?: int|null, tenant_verified?: bool}>
     */
    public function commitments(int $clinicId, string $from, string $to, ?int $ignoreReservation = null, ?int $ignoreAllocation = null): Collection
    {
        $rows = collect();
        ClinicReservation::where('clinic_id', $clinicId)->effective()
            ->where('starts_on', '<', $to)->where('ends_on', '>', $from)
            ->when($ignoreReservation, fn ($q) => $q->whereKeyNot($ignoreReservation))
            ->get()->each(fn ($r) => $rows->push(['type' => 'reservation', 'id' => $r->id, 'starts_on' => $r->starts_on, 'ends_on' => $r->ends_on]));

        ClinicAllocation::with('tenant:id,user_id,verified_at')->where('clinic_id', $clinicId)->occupying()
            ->where('starts_on', '<', $to)->whereRaw('COALESCE(effective_end, ends_on) > ?', [$from])
            ->when($ignoreAllocation, fn ($q) => $q->whereKeyNot($ignoreAllocation))
            ->get()->each(fn ($a) => $rows->push([
                'type' => 'allocation', 'id' => $a->id, 'starts_on' => $a->starts_on, 'ends_on' => $a->occupiedUntil(),
                'tenant_user_id' => $a->tenant->user_id, 'tenant_verified' => $a->tenant->isVerified(),
            ]));

        ClinicBlock::where('clinic_id', $clinicId)->unreleased()
            ->where('starts_on', '<', $to)->where('ends_on', '>', $from)
            ->get()->each(fn ($b) => $rows->push(['type' => 'block', 'id' => $b->id, 'starts_on' => $b->starts_on, 'ends_on' => $b->ends_on]));

        return $rows->sortBy('starts_on')->values();
    }

    /**
     * Everything that stops [from, to) being committed to this clinic.
     *
     * @param  Tenant|null  $tenant  the prospective tenant: only their own doctor account's appointments are compatible
     * @return list<array<string, mixed>>
     */
    public function conflicts(Clinic $clinic, string $from, string $to, ?Tenant $tenant = null, ?int $ignoreReservation = null, ?int $ignoreAllocation = null, bool $requireActive = true): array
    {
        $found = [];
        if ($requireActive && ($clinic->operational_status !== ClinicStatus::Active || ! $clinic->building?->active)) {
            $found[] = ['type' => 'clinic_status'];
        }
        foreach ($this->commitments($clinic->id, $from, $to, $ignoreReservation, $ignoreAllocation) as $c) {
            $found[] = ['type' => $c['type'], 'starts_on' => $c['starts_on'], 'ends_on' => $c['ends_on']];
        }
        if ($clinic->consultation_room_id) {
            $own = $tenant?->user_id && $tenant->isVerified()
                ? DoctorProfile::where('user_id', $tenant->user_id)->pluck('id')->all() : [];
            $appointments = Appointment::holding()->where('mode', 'in_clinic')->where('consultation_room_id', $clinic->consultation_room_id)
                ->overlapping($this->toUtc($from), $this->toUtc($to))
                ->when($own, fn ($q) => $q->whereNotIn('doctor_id', $own))
                ->orderBy('starts_at')->get(['reference', 'starts_at']);
            foreach ($appointments as $a) {
                $found[] = ['type' => 'appointment', 'reference' => $a->reference, 'starts_at' => $a->starts_at->toIso8601String()];
            }
        }

        return $found;
    }

    /** @throws ApiException 409 CLINIC_UNAVAILABLE, or APPOINTMENT_CONFLICT when only consultations are in the way */
    public function assertFree(Clinic $clinic, string $from, string $to, ?Tenant $tenant = null, ?int $ignoreReservation = null, ?int $ignoreAllocation = null): void
    {
        $found = $this->conflicts($clinic, $from, $to, $tenant, $ignoreReservation, $ignoreAllocation);
        if ($found === []) {
            return;
        }
        $onlyAppointments = collect($found)->every(fn ($c) => $c['type'] === 'appointment');

        throw $onlyAppointments
            ? new ApiException(409, 'APPOINTMENT_CONFLICT', 'The clinic has consultation appointments in this period. Resolve them first.', details: ['conflicts' => $found])
            : new ApiException(409, 'CLINIC_UNAVAILABLE', 'The clinic is not available for this period.', details: ['conflicts' => $found]);
    }

    /**
     * For appointment slot generation: UTC ranges in [fromUtc, toUtc) during which a room cannot take consultations.
     *
     * @return Collection<int, object{starts_at: CarbonImmutable, ends_at: CarbonImmutable}>
     */
    public function roomBusyRanges(int $roomId, CarbonInterface $fromUtc, CarbonInterface $toUtc, ?int $doctorUserId = null): Collection
    {
        $clinic = Clinic::with('building:id,active')->where('consultation_room_id', $roomId)->first(['id', 'building_id', 'operational_status', 'consultation_room_id']);
        if (! $clinic) {
            return collect();
        }
        $range = fn (CarbonInterface $s, CarbonInterface $e) => (object) ['starts_at' => CarbonImmutable::instance($s), 'ends_at' => CarbonImmutable::instance($e)];
        if ($clinic->operational_status !== ClinicStatus::Active || ! $clinic->building->active) {
            return collect([$range($fromUtc, $toUtc)]);
        }
        $zone = config('uhc.business_timezone');
        $from = CarbonImmutable::instance($fromUtc)->setTimezone($zone)->toDateString();
        $local = CarbonImmutable::instance($toUtc)->setTimezone($zone);
        $to = ($local->isStartOfDay() ? $local : $local->addDay())->toDateString();

        return $this->commitments($clinic->id, $from, $to)
            // The tenant's own doctor keeps access to their own room (approved location + verified tenant link).
            ->reject(fn ($c) => $c['type'] === 'allocation' && $doctorUserId !== null && $c['tenant_verified'] && $c['tenant_user_id'] === $doctorUserId)
            ->map(fn ($c) => $range($this->toUtc($c['starts_on']), $this->toUtc($c['ends_on'])))
            ->values();
    }

    /** Local midnight of a rental date, as a UTC instant. 2027-01-01 → 2026-12-31T18:30:00Z. */
    public function toUtc(string $localDate): CarbonImmutable
    {
        return CarbonImmutable::parse($localDate, config('uhc.business_timezone'))->startOfDay()->utc();
    }

    public static function today(): string
    {
        return now(config('uhc.business_timezone'))->toDateString();
    }
}
