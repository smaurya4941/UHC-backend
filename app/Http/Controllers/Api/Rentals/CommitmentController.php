<?php

namespace App\Http\Controllers\Api\Rentals;

use App\Enums\AllocationStatus;
use App\Enums\ReservationStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Rentals\CreateAllocationRequest;
use App\Http\Resources\RentalPresenter as P;
use App\Models\ClinicAllocation;
use App\Models\ClinicReservation;
use App\Services\Rentals\ClinicConflicts;
use App\Services\Rentals\ManageAllocations;
use App\Services\Rentals\ManageReservations;
use App\Support\Idempotency;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Reservations and allocations (permission rentals.manage). Creating either needs an Idempotency-Key header.
 * A retry with the same key and body returns the original record with 200 and creates nothing twice.
 */
class CommitmentController extends Controller
{
    public function __construct(private ManageReservations $reservations, private ManageAllocations $allocations, private Idempotency $idempotency) {}

    // ------------------------------------------------------------------ reservations

    /** GET /admin/reservations?clinic_id=&status= (status is date-aware: a lapsed hold counts as expired) */
    public function reservationIndex(Request $r): JsonResponse
    {
        $r->validate(['clinic_id' => 'nullable|integer', 'enquiry_id' => 'nullable|integer', 'status' => ['nullable', Rule::enum(ReservationStatus::class)], 'page' => 'integer|min:1', 'per_page' => 'integer|between:1,100']);
        $q = ClinicReservation::with(['clinic', 'enquiry'])
            ->when($r->query('clinic_id'), fn ($q, $v) => $q->where('clinic_id', $v))
            ->when($r->query('enquiry_id'), fn ($q, $v) => $q->where('enquiry_id', $v));
        match ($r->query('status')) {
            'active' => $q->effective(),
            'expired' => $q->where(fn ($q) => $q->where('status', 'expired')->orWhere(fn ($q) => $q->where('status', 'active')->where('expires_at', '<=', now()))),
            null => null,
            default => $q->where('status', $r->query('status')),
        };

        return response()->json(P::page($q->orderByDesc('id')->paginate($r->integer('per_page', 20)), fn ($x) => P::reservation($x)));
    }

    public function reservationShow(ClinicReservation $reservation): JsonResponse
    {
        return response()->json(['data' => P::reservation($reservation->load(['clinic', 'enquiry']))]);
    }

    public function reservationStore(Request $r): JsonResponse
    {
        $in = $r->validate(['clinic_id' => 'required|integer|min:1', 'enquiry_id' => 'required|integer|min:1',
            'starts_on' => 'required|date_format:Y-m-d', 'ends_on' => 'required|date_format:Y-m-d|after:starts_on']);
        [$reservation, $replayed] = $this->idempotency->run($r->user(), $r->header(Idempotency::HEADER), 'reservations.create', $in,
            fn () => $this->reservations->create($r->user(), $in), fn (string $id) => ClinicReservation::findOrFail($id));

        return response()->json(['data' => P::reservation($reservation->load(['clinic', 'enquiry']))], $replayed ? 200 : 201);
    }

    public function reservationRelease(Request $r, ClinicReservation $reservation): JsonResponse
    {
        $in = $r->validate(['reason' => 'required|string|min:3|max:500']);

        return response()->json(['data' => P::reservation($this->reservations->release($r->user(), $reservation, $in['reason'])->load(['clinic', 'enquiry']))]);
    }

    // ------------------------------------------------------------------ allocations

    /** GET /admin/allocations?clinic_id=&tenant_id=&status= (status is date-aware) */
    public function allocationIndex(Request $r): JsonResponse
    {
        $r->validate(['clinic_id' => 'nullable|integer', 'tenant_id' => 'nullable|integer', 'status' => ['nullable', Rule::enum(AllocationStatus::class)], 'page' => 'integer|min:1', 'per_page' => 'integer|between:1,100']);
        $today = ClinicConflicts::today();
        $q = ClinicAllocation::with(['clinic', 'tenant'])
            ->when($r->query('clinic_id'), fn ($q, $v) => $q->where('clinic_id', $v))
            ->when($r->query('tenant_id'), fn ($q, $v) => $q->where('tenant_id', $v));
        match ($r->query('status')) {
            'active' => $q->whereIn('status', ['scheduled', 'active'])->where('starts_on', '<=', $today)->whereRaw('COALESCE(effective_end, ends_on) > ?', [$today]),
            'scheduled' => $q->where('status', 'scheduled')->where('starts_on', '>', $today),
            'ended' => $q->where(fn ($q) => $q->where('status', 'ended')->orWhere(fn ($q) => $q->whereIn('status', ['scheduled', 'active'])->whereRaw('COALESCE(effective_end, ends_on) <= ?', [$today]))),
            'terminated' => $q->where('status', 'terminated'),
            'cancelled' => $q->where('status', 'cancelled'),
            default => null,
        };

        return response()->json(P::page($q->orderByDesc('starts_on')->orderByDesc('id')->paginate($r->integer('per_page', 20)), fn ($x) => P::allocation($x)));
    }

    public function allocationShow(ClinicAllocation $allocation): JsonResponse
    {
        return response()->json(['data' => P::allocation($allocation->load(['clinic', 'tenant']))]);
    }

    public function allocationStore(CreateAllocationRequest $r): JsonResponse
    {
        $in = $r->validated();
        [$allocation, $replayed] = $this->idempotency->run($r->user(), $r->header(Idempotency::HEADER), 'allocations.create', $in,
            fn () => $this->allocations->create($r->user(), $in), fn (string $id) => ClinicAllocation::findOrFail($id));

        return response()->json(['data' => P::allocation($allocation->load(['clinic', 'tenant']))], $replayed ? 200 : 201);
    }

    public function allocationAmend(Request $r, ClinicAllocation $allocation): JsonResponse
    {
        $in = $r->validate(['ends_on' => 'sometimes|date_format:Y-m-d', 'rent_minor' => 'sometimes|integer|min:0|max:100000000000', 'deposit_minor' => 'sometimes|integer|min:0|max:100000000000',
            'inclusions' => 'sometimes|string|min:2|max:2000', 'reason' => 'required|string|min:3|max:500']);

        return response()->json(['data' => P::allocation($this->allocations->amend($r->user(), $allocation, $in)->load(['clinic', 'tenant']))]);
    }

    public function allocationCancel(Request $r, ClinicAllocation $allocation): JsonResponse
    {
        $in = $r->validate(['reason' => 'required|string|min:3|max:500']);

        return response()->json(['data' => P::allocation($this->allocations->cancel($r->user(), $allocation, $in['reason'])->load(['clinic', 'tenant']))]);
    }

    /** POST /admin/allocations/{id}/terminate {effective_end, reason}: first free day, before the agreed end. */
    public function allocationTerminate(Request $r, ClinicAllocation $allocation): JsonResponse
    {
        $in = $r->validate(['effective_end' => 'required|date_format:Y-m-d', 'reason' => 'required|string|min:3|max:500']);
        $result = $this->allocations->terminate($r->user(), $allocation, $in['effective_end'], $in['reason']);

        return response()->json(['data' => P::allocation($result['allocation']->load(['clinic', 'tenant'])), 'meta' => ['appointments_to_review' => $result['appointments_to_review']]]);
    }
}
