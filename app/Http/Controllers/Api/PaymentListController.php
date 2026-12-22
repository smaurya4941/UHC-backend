<?php

namespace App\Http\Controllers\Api;

use App\Enums\AppointmentStatus;
use App\Enums\PaymentEventType;
use App\Enums\PaymentMethod;
use App\Enums\PaymentOrderStatus;
use App\Enums\Permission;
use App\Exceptions\ApiException;
use App\Models\Appointment;
use App\Models\DoctorProfile;
use App\Models\PatientProfile;
use App\Models\PaymentEvent;
use App\Models\PaymentOrder;
use App\Models\User;
use App\Support\ReferenceCode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Payment lists (22 Dec 2026): who paid what, for each audience.
 *
 *  GET /payments?as=patient|doctor|staff   ledger entries (received, reversed, refunded) with a summary
 *  GET /admin/payment-orders                Razorpay orders: open, paid, failed, duplicates (admin)
 *
 * patient: own payments; doctor: payments for their own consultations; staff (admin, payments.view_all): all,
 * plus the "needs attention" filter: money received for a booking that is not going ahead (cancelled, declined
 * or expired). No refund module exists yet; the admin refunds from the Razorpay dashboard.
 */
class PaymentListController
{
    private const AUDIENCES = ['patient' => Permission::AppointmentsViewOwn, 'doctor' => Permission::AppointmentsHandleAssigned, 'staff' => Permission::PaymentsViewAll];

    /** Stored statuses for which a payment that is still held means the money should go back. */
    private const NOT_GOING_AHEAD = [AppointmentStatus::Cancelled, AppointmentStatus::Rejected, AppointmentStatus::Expired];

    public function index(Request $r): JsonResponse
    {
        $r->validate([
            'as' => 'nullable|in:patient,doctor,staff',
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d|after_or_equal:from',
            'method' => 'nullable|in:online,offline',
            'type' => ['nullable', Rule::enum(PaymentEventType::class)],
            'attention' => 'nullable|boolean',
            'q' => 'nullable|string|max:100',
            'page' => 'integer|min:1',
            'per_page' => 'integer|between:1,100',
        ]);
        $user = $r->user();
        $audience = $this->audience($user, $r->query('as'));
        $zone = config('uhc.business_timezone');

        $q = PaymentEvent::query();
        match ($audience) {
            'patient' => $q->whereIn('appointment_id', Appointment::where('patient_id', PatientProfile::where('user_id', $user->id)->value('id') ?? 0)->select('id')),
            'doctor' => $q->whereIn('appointment_id', Appointment::where('doctor_id', DoctorProfile::where('user_id', $user->id)->value('id') ?? 0)->requested()->select('id')),
            'staff' => null,
        };
        if ($from = $r->query('from')) {
            $q->where('created_at', '>=', CarbonImmutable::parse($from, $zone)->startOfDay()->utc());
        }
        if ($to = $r->query('to')) {
            $q->where('created_at', '<', CarbonImmutable::parse($to, $zone)->addDay()->startOfDay()->utc());
        }
        if ($type = $r->query('type')) {
            $q->where('type', $type);
        }
        if ($method = $r->query('method')) {
            $method === 'online'
                ? $q->where('method', PaymentMethod::Razorpay->value)
                : $q->where(fn (Builder $q) => $q->whereNull('method')->orWhere('method', '<>', PaymentMethod::Razorpay->value));
        }
        if ($audience === 'staff' && $r->boolean('attention')) {
            $this->needsAttention($q);
        }
        if ($audience === 'staff' && ($term = trim((string) $r->query('q'))) !== '') {
            $q->where(fn (Builder $q) => $q->where('gateway_payment_id', $term)->orWhere('gateway_order_id', $term)
                ->orWhereIn('appointment_id', Appointment::where('reference', ReferenceCode::normalize($term))->select('id')));
        }

        $sum = fn (array $types) => (int) (clone $q)->whereIn('type', $types)->sum('amount_minor');
        $received = $sum([PaymentEventType::Received->value]);
        $returned = $sum([PaymentEventType::Refunded->value, PaymentEventType::Reversed->value]);
        $summary = [
            'received_minor' => $received,
            'refunded_or_reversed_minor' => $returned,
            'net_minor' => $received - $returned,
            'payments' => (clone $q)->where('type', PaymentEventType::Received->value)->count(),
            'online_minor' => (int) (clone $q)->where('type', PaymentEventType::Received->value)->where('method', PaymentMethod::Razorpay->value)->sum('amount_minor'),
        ];
        if ($audience === 'staff') {
            $summary['needs_attention'] = $this->needsAttention(PaymentEvent::query())->count();
            $summary['duplicate_online'] = PaymentOrder::where('duplicate', true)->count();
        }

        $page = $q->with(['appointment.doctor', 'appointment.patient.user', 'appointment.paymentEvents', 'recorder'])
            ->orderByDesc('created_at')->orderByDesc('id')->paginate($r->integer('per_page', 20));

        return response()->json([
            'data' => collect($page->items())->map(fn (PaymentEvent $e) => $this->row($e, $audience))->values(),
            'summary' => $summary,
            'meta' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'as' => $audience],
        ]);
    }

    /** Admin: the Razorpay orders behind online payments, including failed and abandoned attempts. */
    public function orders(Request $r): JsonResponse
    {
        $r->validate([
            'status' => ['nullable', Rule::enum(PaymentOrderStatus::class)],
            'duplicate' => 'nullable|boolean',
            'q' => 'nullable|string|max:100',
            'page' => 'integer|min:1',
            'per_page' => 'integer|between:1,100',
        ]);
        $q = PaymentOrder::query();
        if ($status = $r->query('status')) {
            $q->where('status', $status);
        }
        if ($r->boolean('duplicate')) {
            $q->where('duplicate', true);
        }
        if (($term = trim((string) $r->query('q'))) !== '') {
            $q->where(fn (Builder $q) => $q->where('gateway_order_id', $term)->orWhere('gateway_payment_id', $term)
                ->orWhereIn('appointment_id', Appointment::where('reference', ReferenceCode::normalize($term))->select('id')));
        }
        $counts = PaymentOrder::selectRaw('status, COUNT(*) AS n')->groupBy('status')->pluck('n', 'status');
        $page = $q->with(['appointment.doctor', 'appointment.patient.user'])->orderByDesc('id')->paginate($r->integer('per_page', 20));
        $now = now();

        return response()->json([
            'data' => collect($page->items())->map(fn (PaymentOrder $o) => [
                'id' => (string) $o->id,
                'order_id' => $o->gateway_order_id,
                'status' => $o->status->value,
                'amount_minor' => $o->amount_minor,
                'currency' => $o->currency,
                'payment_id' => $o->gateway_payment_id,
                'payment_method' => $o->payment_method,
                'failed_attempts' => $o->failed_attempts,
                'failure_reason' => $o->failure_reason,
                'duplicate' => $o->duplicate,
                'paid_at' => $o->paid_at?->toIso8601String(),
                'created_at' => $o->created_at->toIso8601String(),
                'appointment' => $this->appointment($o->appointment, 'staff', $now),
            ])->values(),
            'summary' => collect(PaymentOrderStatus::cases())->mapWithKeys(fn ($s) => [$s->value => (int) ($counts[$s->value] ?? 0)])->all()
                + ['duplicate' => PaymentOrder::where('duplicate', true)->count()],
            'meta' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    /** Received, still held (no reversal or refund points at it), for a booking that is not going ahead. */
    private function needsAttention(Builder $q): Builder
    {
        return $q->where('type', PaymentEventType::Received->value)
            ->whereNotExists(fn ($s) => $s->from('payment_events as later')->whereColumn('later.prior_event_id', 'payment_events.id'))
            ->whereIn('appointment_id', Appointment::whereIn('status', array_map(fn ($s) => $s->value, self::NOT_GOING_AHEAD))->select('id'));
    }

    private function row(PaymentEvent $e, string $audience): array
    {
        $a = $e->appointment;
        $staff = $audience === 'staff';
        $held = $e->type === PaymentEventType::Received && ! $a->paymentEvents->contains(fn (PaymentEvent $x) => $x->prior_event_id === $e->id);

        return [
            'id' => (string) $e->id,
            'type' => $e->type->value,
            'amount_minor' => $e->amount_minor,
            'method' => $e->method?->value,
            'online' => $e->isOnline(),
            'payment_id' => $e->gateway_payment_id,
            'paid_at' => ($e->received_at ?? $e->created_at)->toIso8601String(),
            'created_at' => $e->created_at->toIso8601String(),
            // Money held for a booking that is not going ahead: refund it from the Razorpay dashboard (or in person).
            'attention' => $held && in_array($a->status, self::NOT_GOING_AHEAD, true) ? 'refund_due' : null,
            'appointment' => $this->appointment($a, $audience, now()),
        ] + ($staff ? [
            'order_id' => $e->gateway_order_id,
            'reference' => $e->reference,
            'note' => $e->note,
            'reason' => $e->reason,
            'recorded_by' => $e->recorder?->name,
        ] : []);
    }

    private function appointment(Appointment $a, string $audience, $now): array
    {
        return [
            'reference' => $a->reference,
            'status' => $a->effectiveStatus($now)->value,
            'mode' => $a->mode,
            'starts_at' => $a->starts_at->toIso8601String(),
            'fee_minor' => $a->fee_minor,
            'doctor' => ['slug' => $a->doctor->slug, 'name' => $a->doctor->legal_name],
            // The patient's own list does not need their name; doctors and staff do.
            'patient' => $audience === 'patient' ? null : ['name' => $a->patient->displayName()],
        ];
    }

    private function audience(User $user, ?string $requested): string
    {
        if ($requested !== null) {
            if (! $user->hasPermission(self::AUDIENCES[$requested])) {
                throw new ApiException(403, 'FORBIDDEN', 'You cannot list payments as '.$requested.'.');
            }

            return $requested;
        }
        foreach (['staff', 'doctor', 'patient'] as $audience) {
            if ($user->hasPermission(self::AUDIENCES[$audience])) {
                return $audience;
            }
        }

        throw new ApiException(403, 'FORBIDDEN', 'You are not allowed to view payments.');
    }
}
