<?php

namespace App\Models;

use App\Enums\Gender;
use Database\Factories\PatientProfileFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A patient. Either linked to a login (`user_id`) or an assisted record created by
 * reception for someone without an account (`full_name` + `phone`, user_id NULL).
 */
class PatientProfile extends Model
{
    /** @use HasFactory<PatientProfileFactory> */
    use HasFactory;

    protected $fillable = [
        'date_of_birth',
        'gender',
        'address',
        'emergency_contact_name',
        'emergency_contact_phone',
    ];

    protected function casts(): array
    {
        return [
            'date_of_birth' => 'date',
            'gender' => Gender::class,
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function appointments(): HasMany
    {
        return $this->hasMany(Appointment::class, 'patient_id');
    }

    public function isAssisted(): bool
    {
        return $this->user_id === null;
    }

    public function displayName(): string
    {
        return $this->user?->name ?? (string) $this->full_name;
    }

    public function contactPhone(): ?string
    {
        return $this->user?->phone ?? $this->phone;
    }

    public function contactEmail(): ?string
    {
        return $this->user?->email ?? $this->email;
    }
}
