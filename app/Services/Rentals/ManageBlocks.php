<?php

namespace App\Services\Rentals;

use App\Exceptions\ApiException;
use App\Models\Clinic;
use App\Models\ClinicBlock;
use App\Models\User;
use App\Support\Audit;

/**
 * Maintenance date blocks (FR-CLN-012, Phase 2 §6.7.1). A block is a period, separate from the clinic's
 * current operational state: a clinic can be open today and blocked next month.
 *
 * Planned maintenance over a tenancy, a hold or a consultation is rejected. Emergency maintenance is allowed:
 * the block is created and flagged, new commitments are blocked from now on, and the affected ones are
 * returned for staff to resolve one by one. Nothing is cancelled automatically, and an emergency is never
 * a way to create a new incompatible tenancy (the allocation writer still checks blocks).
 */
class ManageBlocks
{
    public function __construct(private ClinicConflicts $conflicts, private RentalEvents $events) {}

    /**
     * @param  array{starts_on: string, ends_on: string, reason: string, emergency?: bool}  $in  ends_on is exclusive
     * @return array{block: ClinicBlock, conflicts: list<array<string, mixed>>}
     */
    public function create(User $actor, int $clinicId, array $in): array
    {
        $emergency = (bool) ($in['emergency'] ?? false);

        return ClinicLock::run($clinicId, function (Clinic $clinic) use ($actor, $in, $emergency) {
            // Other maintenance may overlap harmlessly; only tenancies, holds and consultations matter.
            $found = collect($this->conflicts->conflicts($clinic, $in['starts_on'], $in['ends_on'], requireActive: false))
                ->reject(fn ($c) => $c['type'] === 'block')->values()->all();
            if ($found && ! $emergency) {
                $onlyAppointments = collect($found)->every(fn ($c) => $c['type'] === 'appointment');

                throw new ApiException(409, $onlyAppointments ? 'APPOINTMENT_CONFLICT' : 'CLINIC_UNAVAILABLE',
                    'This period overlaps rentals, holds or consultations. Resolve them first, or record an emergency.', details: ['conflicts' => $found]);
            }
            $block = ClinicBlock::create([
                'clinic_id' => $clinic->id, 'starts_on' => $in['starts_on'], 'ends_on' => $in['ends_on'],
                'reason' => $in['reason'], 'emergency' => $emergency, 'created_by' => $actor->id,
            ]);
            Audit::record($emergency ? 'clinic.block_emergency' : 'clinic.block_created', $block, null,
                ['clinic_id' => $clinic->id, 'starts_on' => $block->starts_on, 'ends_on' => $block->ends_on, 'conflicts' => count($found)], $in['reason'], $actor->id);
            if ($emergency && $found) {
                $this->events->notifyStaff('rental.emergency_maintenance', 'block:'.$block->id, $actor->id);
            }

            return ['block' => $block, 'conflicts' => $emergency ? $found : []];
        });
    }

    public function release(User $actor, ClinicBlock $block, string $reason): ClinicBlock
    {
        return ClinicLock::run($block->clinic_id, function (Clinic $clinic) use ($actor, $block, $reason) {
            $b = ClinicBlock::whereKey($block->id)->lockForUpdate()->firstOrFail();
            if ($b->released_at !== null) {
                throw new ApiException(409, 'INVALID_STATUS_TRANSITION', 'This maintenance block is already released.');
            }
            $b->released_at = now();
            $b->save();
            Audit::record('clinic.block_released', $b, ['released' => false], ['released' => true], $reason, $actor->id);

            return $b;
        });
    }
}
