<?php

namespace App\Models;

use App\Enums\ClinicStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A rentable clinic room. Operational status and publication are stored and independent;
 * occupancy is derived (App\Services\Rentals\ClinicAvailability).
 */
class Clinic extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'operational_status' => ClinicStatus::class,
            'published' => 'boolean',
            'show_price' => 'boolean',
            'rent_minor' => 'integer',
            'deposit_minor' => 'integer',
            'version' => 'integer',
        ];
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }

    public function floor(): BelongsTo
    {
        return $this->belongsTo(Floor::class);
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(ConsultationRoom::class, 'consultation_room_id');
    }

    public function facilities(): BelongsToMany
    {
        return $this->belongsToMany(Facility::class, 'clinic_facilities')->orderBy('facilities.name');
    }

    public function specializations(): BelongsToMany
    {
        return $this->belongsToMany(Specialization::class, 'clinic_specialties')->orderBy('specializations.name');
    }

    public function images(): HasMany
    {
        return $this->hasMany(ClinicImage::class)->orderBy('sort_order')->orderBy('id');
    }

    public function blocks(): HasMany
    {
        return $this->hasMany(ClinicBlock::class);
    }

    public function reservations(): HasMany
    {
        return $this->hasMany(ClinicReservation::class);
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(ClinicAllocation::class);
    }

    /** Eligible to appear publicly: published, active, in an active building (FR-CLN-008/009). */
    public function scopePublic($query)
    {
        return $query->where('published', true)->where('operational_status', ClinicStatus::Active->value)
            ->whereHas('building', fn ($b) => $b->where('active', true));
    }
}
