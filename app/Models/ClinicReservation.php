<?php

namespace App\Models;

use App\Enums\ReservationStatus;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A temporary hold (default 48 h) on a clinic for a rental interval [starts_on, ends_on).
 * A stored `active` hold past `expires_at` is already ineffective: correctness never waits for the scheduler.
 */
class ClinicReservation extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['status' => ReservationStatus::class, 'expires_at' => 'datetime'];
    }

    public function isEffective(?CarbonInterface $now = null): bool
    {
        return $this->status === ReservationStatus::Active && $this->expires_at->gt($now ?? now());
    }

    public function effectiveStatus(?CarbonInterface $now = null): ReservationStatus
    {
        return $this->status === ReservationStatus::Active && ! $this->isEffective($now) ? ReservationStatus::Expired : $this->status;
    }

    public function scopeEffective($query, ?CarbonInterface $now = null)
    {
        return $query->where('status', ReservationStatus::Active->value)->where('expires_at', '>', $now ?? now());
    }

    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    public function enquiry(): BelongsTo
    {
        return $this->belongsTo(RentalEnquiry::class, 'enquiry_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
