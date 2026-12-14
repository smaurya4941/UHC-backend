<?php

namespace App\Services\Rentals;

use App\Enums\ClinicStatus;
use App\Models\Clinic;
use App\Models\ClinicAllocation;
use App\Models\ClinicBlock;
use App\Models\ClinicReservation;
use Illuminate\Support\Collection;

/**
 * Derived display status and occupancy (RULE-RENT-13). Nothing here is stored.
 * Precedence (Phase 2 §6.7.2): maintenance → occupied → reserved → available.
 */
class ClinicAvailability
{
    /**
     * @param  Collection<int, Clinic>  $clinics
     * @return array<int, array{status: string, available_from: string|null}>
     */
    public function displayFor(Collection $clinics, ?string $date = null): array
    {
        $date ??= ClinicConflicts::today();
        $ids = $clinics->pluck('id')->all();
        $blocks = ClinicBlock::whereIn('clinic_id', $ids)->unreleased()->where('starts_on', '<=', $date)->where('ends_on', '>', $date)->pluck('clinic_id')->flip();
        $reserved = ClinicReservation::whereIn('clinic_id', $ids)->effective()->where('starts_on', '<=', $date)->where('ends_on', '>', $date)->pluck('clinic_id')->flip();
        // Every non-cancelled tenancy that has not ended yet, per clinic, to find where an occupied stretch finishes.
        $allocations = ClinicAllocation::whereIn('clinic_id', $ids)->occupying()->whereRaw('COALESCE(effective_end, ends_on) > ?', [$date])
            ->orderBy('starts_on')->get()->groupBy('clinic_id');

        $out = [];
        foreach ($clinics as $clinic) {
            $mine = $allocations->get($clinic->id, collect());
            $covering = $mine->first(fn ($a) => $a->starts_on <= $date);
            $out[$clinic->id] = match (true) {
                $clinic->operational_status === ClinicStatus::Inactive => ['status' => 'inactive', 'available_from' => null],
                $clinic->operational_status === ClinicStatus::Maintenance || isset($blocks[$clinic->id]) => ['status' => 'maintenance', 'available_from' => null],
                $covering !== null => ['status' => 'occupied', 'available_from' => $this->freeFrom($mine, $covering->occupiedUntil())],
                isset($reserved[$clinic->id]) => ['status' => 'reserved', 'available_from' => null],
                default => ['status' => 'available', 'available_from' => null],
            };
        }

        return $out;
    }

    /** Is [from, to) free of every blocking commitment, including consultations? Advisory (final check is transactional). */
    public function periodIsFree(Clinic $clinic, string $from, string $to): bool
    {
        return app(ClinicConflicts::class)->conflicts($clinic->loadMissing('building'), $from, $to) === [];
    }

    /** First date after consecutive tenancies, so "available from" never points into the next tenancy. */
    private function freeFrom(Collection $allocations, string $end): string
    {
        do {
            $next = $allocations->first(fn ($a) => $a->starts_on <= $end && $a->occupiedUntil() > $end);
            $end = $next ? $next->occupiedUntil() : $end;
        } while ($next);

        return $end;
    }

    /** @return array<string, mixed> counts for the occupancy summary (FR-ADM-001) */
    public function occupancy(?string $date = null): array
    {
        $date ??= ClinicConflicts::today();
        $clinics = Clinic::all(['id', 'operational_status']);
        $display = $this->displayFor($clinics, $date);
        $counts = collect($display)->countBy('status');
        // Tenancy occupancy counts effective allocations even in a room that is currently under maintenance.
        $allocated = ClinicAllocation::occupying()->where('starts_on', '<=', $date)->whereRaw('COALESCE(effective_end, ends_on) > ?', [$date])->distinct()->count('clinic_id');
        $total = $clinics->count();

        return [
            'date' => $date,
            'total_clinics' => $total,
            'by_status' => ['available' => $counts['available'] ?? 0, 'reserved' => $counts['reserved'] ?? 0, 'occupied' => $counts['occupied'] ?? 0,
                'maintenance' => $counts['maintenance'] ?? 0, 'inactive' => $counts['inactive'] ?? 0],
            'clinics_with_tenancy' => $allocated,
            // Definition (FR-ADM-001): clinics with an effective allocation today ÷ all managed clinics.
            'occupancy_rate_percent' => $total > 0 ? round($allocated / $total * 100, 1) : 0.0,
        ];
    }
}
