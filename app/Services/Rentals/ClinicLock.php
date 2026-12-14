<?php

namespace App\Services\Rentals;

use App\Exceptions\ApiException;
use App\Models\Clinic;
use App\Models\ConsultationRoom;
use App\Support\Transaction;
use Closure;

/**
 * The single lock protocol for everything that commits a clinic (Phase 4 §7, D-25).
 *
 * Global order: doctor → ROOM → CLINIC → patient → appointment. A rental writer has no doctor, so it takes
 * room → clinic; the booking writers already hold doctor → room and then call lockLinked() for the clinic.
 * Both paths therefore lock the same two rows in the same order, and two writers for one physical
 * space are serialized even though one starts from a doctor and the other from a clinic.
 *
 *   ClinicLock::run($clinicId, function (Clinic $clinic) { ...check conflicts, write... });
 */
class ClinicLock
{
    private const RESTART = '__restart__';

    /**
     * @template T
     *
     * @param  Closure(Clinic): T  $work  runs inside the transaction with the clinic row locked
     * @return T
     */
    public static function run(int $clinicId, Closure $work): mixed
    {
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $roomId = Clinic::whereKey($clinicId)->value('consultation_room_id');
            $result = Transaction::run(function () use ($clinicId, $roomId, $work) {
                if ($roomId) {
                    ConsultationRoom::whereKey($roomId)->lockForUpdate()->first();
                }
                $clinic = Clinic::with('building')->whereKey($clinicId)->lockForUpdate()->first();
                if (! $clinic) {
                    throw new ApiException(404, 'NOT_FOUND', 'Clinic not found.');
                }
                // The room link changed between the pre-read and the lock: restart with the right room.
                if ($clinic->consultation_room_id !== $roomId) {
                    return self::RESTART;
                }

                return $work($clinic);
            });
            if ($result !== self::RESTART) {
                return $result;
            }
        }

        throw new ApiException(503, 'TRY_AGAIN', 'The system is busy. Please try again.');
    }

    /**
     * For booking writers that already hold doctor → room: lock the clinic that is that room.
     * Call it right after the room lock, before the patient row.
     */
    public static function lockLinked(?int $roomId): ?Clinic
    {
        return $roomId ? Clinic::where('consultation_room_id', $roomId)->lockForUpdate()->first() : null;
    }
}
