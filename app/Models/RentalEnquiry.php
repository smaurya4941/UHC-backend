<?php

namespace App\Models;

use App\Enums\EnquiryStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RentalEnquiry extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'status' => EnquiryStatus::class,
            'budget_minor' => 'integer',
            'preferred_visit' => 'datetime',
            'consent_at' => 'datetime',
            'next_follow_up_at' => 'datetime',
            'version' => 'integer',
        ];
    }

    /** The public reference is the route key (never the numeric id) for the guest API. */
    public function getRouteKeyName(): string
    {
        return 'reference';
    }

    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function notes(): HasMany
    {
        return $this->hasMany(EnquiryNote::class, 'enquiry_id')->orderBy('id');
    }

    public function visits(): HasMany
    {
        return $this->hasMany(RentalVisit::class, 'enquiry_id')->orderBy('id');
    }

    public function reservations(): HasMany
    {
        return $this->hasMany(ClinicReservation::class, 'enquiry_id');
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(ClinicAllocation::class, 'enquiry_id');
    }
}
