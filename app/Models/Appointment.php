<?php

namespace App\Models;

use App\Enums\AppointmentSource;
use App\Enums\AppointmentStatus;
use App\Enums\RescheduleStatus;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A consultation booking. Times are UTC. Fee, duration, mode and location are snapshots (RULE-APT-04).
 *
 * The stored status of a pending booking may lag behind its expiry: always read
 * effectiveStatus(), which applies `now >= expires_at` (RULE-APT-03).
 */
class Appointment extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'status' => AppointmentStatus::class,
            'source' => AppointmentSource::class,
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'expires_at' => 'datetime',
            'consent_at' => 'datetime',
            'checked_in_at' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'reason_for_visit' => 'encrypted',
            'fee_minor' => 'integer',
            'duration_minutes' => 'integer',
            'reschedule_count' => 'integer',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'reference';
    }

    public function doctor(): BelongsTo
    {
        return $this->belongsTo(DoctorProfile::class, 'doctor_id');
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(PatientProfile::class, 'patient_id');
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(ConsultationRoom::class, 'consultation_room_id');
    }

    public function history(): HasMany
    {
        return $this->hasMany(AppointmentHistory::class);
    }

    public function rescheduleRequests(): HasMany
    {
        return $this->hasMany(RescheduleRequest::class);
    }

    public function meetingLink(): HasOne
    {
        return $this->hasOne(MeetingLink::class);
    }

    public function prescriptions(): HasMany
    {
        return $this->hasMany(Prescription::class)->orderBy('version');
    }

    public function paymentEvents(): HasMany
    {
        return $this->hasMany(PaymentEvent::class)->orderBy('id');
    }

    /** Derived from the ordered ledger: the last event decides (FR-PAY). Needs `paymentEvents` loaded or loadable. */
    public function paymentStatus(): \App\Enums\PaymentStatus
    {
        if ($this->fee_minor <= 0) {
            return \App\Enums\PaymentStatus::NotRequired;
        }
        $this->loadMissing('paymentEvents');

        return match ($this->paymentEvents->last()?->type) {
            \App\Enums\PaymentEventType::Received => \App\Enums\PaymentStatus::Paid,
            \App\Enums\PaymentEventType::Reversed => \App\Enums\PaymentStatus::Reversed,
            \App\Enums\PaymentEventType::Refunded => \App\Enums\PaymentStatus::Refunded,
            default => \App\Enums\PaymentStatus::Unpaid,
        };
    }

    public function pendingReschedule(): HasOne
    {
        return $this->hasOne(RescheduleRequest::class)->where('status', RescheduleStatus::Pending->value)->where('expires_at', '>', now());
    }

    public function isExpired(?CarbonInterface $now = null): bool
    {
        return $this->status === AppointmentStatus::PendingConfirmation && $this->expires_at->lte($now ?? now());
    }

    public function effectiveStatus(?CarbonInterface $now = null): AppointmentStatus
    {
        return $this->isExpired($now) ? AppointmentStatus::Expired : $this->status;
    }

    /** Appointments that hold time now: unexpired pending, confirmed, in progress. */
    public function scopeHolding(Builder $q, ?CarbonInterface $now = null): Builder
    {
        $now ??= now();

        return $q->where(fn ($q) => $q->whereIn('status', [AppointmentStatus::Confirmed->value, AppointmentStatus::InProgress->value])
            ->orWhere(fn ($q) => $q->where('status', AppointmentStatus::PendingConfirmation->value)->where('expires_at', '>', $now)));
    }

    /** Half-open overlap: existing.start < end AND existing.end > start (RULE-APT-02). */
    public function scopeOverlapping(Builder $q, CarbonInterface $start, CarbonInterface $end): Builder
    {
        // Bindings are formatted in the value's own timezone, and columns hold UTC: convert first.
        return $q->where('starts_at', '<', CarbonImmutable::instance($end)->utc())->where('ends_at', '>', CarbonImmutable::instance($start)->utc());
    }

    /** Filter by the status a user would see (expired pending counts as expired). */
    public function scopeWhereEffectiveStatus(Builder $q, string $status, ?CarbonInterface $now = null): Builder
    {
        $now ??= now();

        return match ($status) {
            AppointmentStatus::PendingConfirmation->value => $q->where('status', $status)->where('expires_at', '>', $now),
            AppointmentStatus::Expired->value => $q->where(fn ($q) => $q->where('status', $status)
                ->orWhere(fn ($q) => $q->where('status', AppointmentStatus::PendingConfirmation->value)->where('expires_at', '<=', $now))),
            default => $q->where('status', $status),
        };
    }
}
