<?php

namespace App\Http\Controllers\Api;

use App\Enums\AppointmentStatus;
use App\Enums\Permission;
use App\Exceptions\ApiException;
use App\Http\Requests\Appointments\AppointmentActionRequest;
use App\Http\Requests\Appointments\BookAppointmentRequest;
use App\Http\Resources\AppointmentHistoryResource;
use App\Http\Resources\AppointmentResource;
use App\Models\Appointment;
use App\Models\DoctorProfile;
use App\Models\PatientProfile;
use App\Models\User;
use App\Policies\AppointmentPolicy;
use App\Services\Appointments\BookAppointment;
use App\Services\Appointments\ChangeAppointment;
use App\Support\Idempotency;
use App\Support\ReferenceCode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Appointments API (Phase 7). Thin: validation in FormRequests, rules in
 * App\Services\Appointments + AppointmentPolicy, output in AppointmentResource.
 * A record the user may not see is a 404, never a 403 (no existence leak).
 */
class AppointmentController
{
    private const AUDIENCES = ['patient' => Permission::AppointmentsViewOwn, 'doctor' => Permission::AppointmentsHandleAssigned, 'staff' => Permission::AppointmentsManage];

    public function __construct(private AppointmentPolicy $policy, private Idempotency $idempotency) {}

    /**
     * GET /appointments?as=patient|doctor|staff. Default audience: staff, then doctor, then patient.
     * Dates are Asia/Kolkata calendar days (inclusive).
     */
    public function index(Request $r): JsonResponse
    {
        $r->validate([
            'as' => 'nullable|in:patient,doctor,staff',
            'status' => ['nullable', Rule::enum(AppointmentStatus::class)],
            'scope' => 'nullable|in:upcoming,past',
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d|after_or_equal:from',
            'mode' => 'nullable|in:online,in_clinic',
            'doctor_id' => 'nullable|integer|min:1',
            'patient_id' => 'nullable|integer|min:1',
            'q' => 'nullable|string|max:100',
            'page' => 'integer|min:1',
            'per_page' => 'integer|between:1,100',
        ]);
        $user = $r->user();
        $q = Appointment::with(['doctor', 'patient.user', 'pendingReschedule', 'meetingLink', 'paymentEvents']);
        $audience = $this->audience($user, $r->query('as'));
        $now = now();
        $status = $r->query('status');
        // Prepaid booking: an unpaid hold is the patient's business until it is paid. Doctors see only requests;
        // staff see requests plus anything with money on it (a late or cancelled payment needs their attention);
        // the patient also sees a hold they can still pay. A hold that lapsed unpaid is hidden from everyone.
        $paid = fn (Builder $q) => $q->whereHas('paymentEvents');
        match ($audience) {
            'patient' => $q->where('patient_id', PatientProfile::where('user_id', $user->id)->value('id') ?? 0)
                ->where(fn (Builder $q) => $q->requested()->orWhere($paid)
                    ->orWhere(fn (Builder $q) => $q->where('status', AppointmentStatus::AwaitingPayment->value)->where('expires_at', '>', $now))),
            'doctor' => $q->where('doctor_id', DoctorProfile::where('user_id', $user->id)->value('id') ?? 0)->requested(),
            'staff' => $status === AppointmentStatus::AwaitingPayment->value ? null : $q->where(fn (Builder $q) => $q->requested()->orWhere($paid)),
        };
        $zone = config('uhc.business_timezone');
        if ($status) {
            $q->whereEffectiveStatus($status, $now);
        }
        if ($from = $r->query('from')) {
            $q->where('starts_at', '>=', CarbonImmutable::parse($from, $zone)->startOfDay()->utc());
        }
        if ($to = $r->query('to')) {
            $q->where('starts_at', '<', CarbonImmutable::parse($to, $zone)->addDay()->startOfDay()->utc());
        }
        $past = $r->query('scope') === 'past';
        if ($r->query('scope')) {
            // A visit that is completed or marked no-show is over even if its booked end time is still ahead.
            $finished = [AppointmentStatus::Completed->value, AppointmentStatus::NoShow->value];
            $past
                ? $q->where(fn (Builder $q) => $q->where('ends_at', '<=', $now)->orWhereIn('status', $finished))
                : $q->where('ends_at', '>', $now)->whereNotIn('status', $finished);
        }
        // patient_id narrows an audience-scoped list (a doctor sees only their own visits with that patient).
        foreach (['mode', 'doctor_id', 'patient_id'] as $field) {
            if ($value = $r->query($field)) {
                $q->where($field, $value);
            }
        }
        if ($audience === 'staff' && ($term = trim((string) $r->query('q'))) !== '') {
            $q->where(fn (Builder $q) => $q->where('reference', ReferenceCode::normalize($term))
                ->orWhereHas('patient', fn ($p) => $p->where('full_name', 'like', '%'.$term.'%')->orWhere('phone', 'like', '%'.$term.'%')
                    ->orWhereHas('user', fn ($u) => $u->where('name', 'like', '%'.$term.'%')->orWhere('phone', 'like', '%'.$term.'%'))));
        }
        $page = $q->orderBy('starts_at', $past ? 'desc' : 'asc')->orderBy('id')->paginate($r->integer('per_page', 20));

        return response()->json([
            'data' => AppointmentResource::collection($page->items())->resolve($r),
            'meta' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'as' => $audience],
        ]);
    }

    /** POST /appointments (Idempotency-Key required). */
    public function store(BookAppointmentRequest $r, BookAppointment $service): JsonResponse
    {
        $user = $r->user();
        [$appointment] = $this->idempotency->run($user, $r->header(Idempotency::HEADER), 'appointments.create', $r->validated(),
            fn () => $service->handle($user, $r->validated(), $r->ip()),
            fn (string $ref) => $this->findFor($user, $ref));

        return $this->render($r, $appointment, 201);
    }

    public function show(Request $r, string $reference): JsonResponse
    {
        return $this->render($r, $this->findFor($r->user(), $reference));
    }

    public function history(Request $r, string $reference): JsonResponse
    {
        $a = $this->findFor($r->user(), $reference);
        $staff = $this->policy->isStaff($r->user());

        return response()->json(['data' => $a->history()->with('actor')->orderBy('id')->get()
            ->map(fn ($event) => (new AppointmentHistoryResource($event, $a, $staff))->resolve($r))]);
    }

    /** POST /appointments/{reference}/{confirm|reject|cancel|check-in|start|complete|no-show} (Idempotency-Key required). */
    public function act(AppointmentActionRequest $r, string $reference, string $action, ChangeAppointment $service): JsonResponse
    {
        $user = $r->user();
        $a = $this->findFor($user, $reference);
        $action = str_replace('-', '_', $action);
        [$a] = $this->idempotency->run($user, $r->header(Idempotency::HEADER), 'appointments.'.$action.':'.$a->id, $r->validated(),
            fn () => $service->run($user, $a, $action, $r->validated()),
            fn (string $ref) => $this->findFor($user, $ref));

        return $this->render($r, $a);
    }

    /** Loads an appointment the user may see, or 404. */
    public function findFor(User $user, string $reference): Appointment
    {
        $a = Appointment::with(['doctor', 'patient.user', 'pendingReschedule', 'meetingLink', 'paymentEvents'])->where('reference', ReferenceCode::normalize($reference))->first();
        if (! $a || ! $this->policy->canView($user, $a)) {
            throw new ApiException(404, 'NOT_FOUND', 'Appointment not found.');
        }

        return $a;
    }

    private function render(Request $r, Appointment $a, int $status = 200): JsonResponse
    {
        $a = $this->findFor($r->user(), $a->reference);

        return response()->json(['data' => (new AppointmentResource($a))->detailed()->resolve($r)], $status);
    }

    private function audience(User $user, ?string $requested): string
    {
        if ($requested !== null) {
            if (! $user->hasPermission(self::AUDIENCES[$requested])) {
                throw new ApiException(403, 'FORBIDDEN', 'You cannot list appointments as '.$requested.'.');
            }

            return $requested;
        }
        foreach (['staff', 'doctor', 'patient'] as $audience) {
            if ($user->hasPermission(self::AUDIENCES[$audience])) {
                return $audience;
            }
        }

        throw new ApiException(403, 'FORBIDDEN', 'You are not allowed to view appointments.');
    }
}
