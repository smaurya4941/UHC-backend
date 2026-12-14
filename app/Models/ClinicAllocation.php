<?php

namespace App\Models;

use App\Enums\AllocationStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A tenancy agreed offline. [starts_on, ends_on) is the original agreement; `effective_end` (early
 * termination) shortens what is actually occupied without rewriting the original dates.
 * Terms are a snapshot: they never follow later catalogue price edits.
 */
class ClinicAllocation extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'status' => AllocationStatus::class,
            'agreement_confirmed_at' => 'datetime',
            'rent_minor' => 'integer',
            'deposit_minor' => 'integer',
        ];
    }

    /** First day the clinic is free again. */
    public function occupiedUntil(): string
    {
        return $this->effective_end ?? $this->ends_on;
    }

    /** Date-aware status (Phase 2 §6.11), correct even when the scheduler has not run. */
    public function effectiveStatus(?string $today = null): AllocationStatus
    {
        $today ??= now(config('uhc.business_timezone'))->toDateString();

        return match ($this->status) {
            AllocationStatus::Scheduled => $this->occupiedUntil() <= $today ? AllocationStatus::Ended : ($this->starts_on <= $today ? AllocationStatus::Active : AllocationStatus::Scheduled),
            AllocationStatus::Active => $this->occupiedUntil() <= $today ? AllocationStatus::Ended : AllocationStatus::Active,
            default => $this->status,
        };
    }

    /** Everything except cancelled occupies its effective period. */
    public function scopeOccupying($query)
    {
        return $query->where('status', '!=', AllocationStatus::Cancelled->value);
    }

    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function enquiry(): BelongsTo
    {
        return $this->belongsTo(RentalEnquiry::class, 'enquiry_id');
    }

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(ClinicReservation::class, 'reservation_id');
    }
}
