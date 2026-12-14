<?php

namespace App\Http\Controllers\Api;

use App\Enums\RescheduleStatus;
use App\Exceptions\ApiException;
use App\Http\Requests\Appointments\AppointmentActionRequest;
use App\Http\Requests\Appointments\RescheduleRequestRequest;
use App\Http\Resources\RescheduleRequestResource;
use App\Models\DoctorProfile;
use App\Models\PatientProfile;
use App\Models\RescheduleRequest;
use App\Models\User;
use App\Policies\AppointmentPolicy;
use App\Services\Appointments\ManageReschedules;
use App\Support\Idempotency;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Reschedule requests (FRD §6.5). Visibility follows the appointment. */
class RescheduleController
{
    private const WITH = ['appointment.doctor', 'appointment.patient.user', 'appointment.pendingReschedule'];

    public function __construct(private AppointmentPolicy $policy, private Idempotency $idempotency, private AppointmentController $appointments) {}

    /** GET /reschedules?status=pending: requests the user can act on or follow (doctor's/staff's inbox, patient's own). */
    public function index(Request $r): JsonResponse
    {
        $r->validate(['status' => ['nullable', Rule::enum(RescheduleStatus::class)], 'page' => 'integer|min:1', 'per_page' => 'integer|between:1,100']);
        $user = $r->user();
        $q = RescheduleRequest::with(self::WITH);
        if (! $this->policy->isStaff($user)) {
            $doctorId = $user->hasPermission('appointments.handle_assigned') ? DoctorProfile::where('user_id', $user->id)->value('id') : null;
            $patientId = $user->hasPermission('appointments.view_own') ? PatientProfile::where('user_id', $user->id)->value('id') : null;
            if (! $doctorId && ! $patientId) {
                throw new ApiException(403, 'FORBIDDEN', 'You are not allowed to view reschedule requests.');
            }
            $q->whereHas('appointment', fn ($a) => $a->where(fn ($a) => $a->where('doctor_id', $doctorId ?? 0)->orWhere('patient_id', $patientId ?? 0)));
        }
        $now = now();
        match ($r->query('status')) {
            null => null,
            'pending' => $q->where('status', 'pending')->where('expires_at', '>', $now),
            'expired' => $q->where(fn ($q) => $q->where('status', 'expired')->orWhere(fn ($q) => $q->where('status', 'pending')->where('expires_at', '<=', $now))),
            default => $q->where('status', $r->query('status')),
        };
        $page = $q->orderBy('expires_at')->orderBy('id')->paginate($r->integer('per_page', 20));

        return response()->json([
            'data' => RescheduleRequestResource::collection($page->items())->resolve($r),
            'meta' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    /** GET /appointments/{reference}/reschedules */
    public function forAppointment(Request $r, string $reference): JsonResponse
    {
        $a = $this->appointments->findFor($r->user(), $reference);
        $items = RescheduleRequest::with(self::WITH)->where('appointment_id', $a->id)->orderByDesc('id')->get();

        return response()->json(['data' => RescheduleRequestResource::collection($items)->resolve($r)]);
    }

    /** POST /appointments/{reference}/reschedules (Idempotency-Key required). */
    public function store(RescheduleRequestRequest $r, string $reference, ManageReschedules $service): JsonResponse
    {
        $user = $r->user();
        $a = $this->appointments->findFor($user, $reference);
        [$request] = $this->idempotency->run($user, $r->header(Idempotency::HEADER), 'reschedules.create:'.$a->id, $r->validated(),
            fn () => $service->request($user, $a, $r->validated()),
            fn (string $id) => $this->findFor($user, $id));

        return $this->render($r, $request, 201);
    }

    /** POST /reschedules/{id}/{approve|reject|withdraw} (Idempotency-Key required). */
    public function act(AppointmentActionRequest $r, string $id, string $action, ManageReschedules $service): JsonResponse
    {
        $user = $r->user();
        $request = $this->findFor($user, $id);
        [$request] = $this->idempotency->run($user, $r->header(Idempotency::HEADER), 'reschedules.'.$action.':'.$request->id, $r->validated(),
            fn () => $service->resolve($user, $request, $action, $r->validated()),
            fn (string $ref) => $this->findFor($user, $ref));

        return $this->render($r, $request);
    }

    private function findFor(User $user, string $id): RescheduleRequest
    {
        $request = ctype_digit($id) ? RescheduleRequest::with(self::WITH)->find($id) : null;
        if (! $request || ! $this->policy->canView($user, $request->appointment)) {
            throw new ApiException(404, 'NOT_FOUND', 'Reschedule request not found.');
        }

        return $request;
    }

    private function render(Request $r, RescheduleRequest $request, int $status = 200): JsonResponse
    {
        return response()->json(['data' => (new RescheduleRequestResource($this->findFor($r->user(), (string) $request->id)))->resolve($r)], $status);
    }
}
