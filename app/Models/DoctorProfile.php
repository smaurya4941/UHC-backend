<?php

namespace App\Models;

use App\Enums\Role;
use App\Enums\VerificationStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class DoctorProfile extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['verification_status' => VerificationStatus::class];
    }

    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function services()
    {
        return $this->hasMany(DoctorService::class, 'doctor_id');
    }

    public function documents()
    {
        return $this->hasMany(DoctorDocument::class, 'doctor_id');
    }

    public function weekly()
    {
        return $this->hasMany(WeeklyAvailability::class, 'doctor_id');
    }

    public function exceptions()
    {
        return $this->hasMany(ScheduleException::class, 'doctor_id');
    }

    public function room()
    {
        return $this->belongsTo(ConsultationRoom::class, 'consultation_room_id');
    }

    public function languages()
    {
        return $this->belongsToMany(Language::class, 'doctor_languages', 'doctor_id', 'language_id');
    }

    public function specializations()
    {
        return $this->belongsToMany(Specialization::class, 'doctor_specializations', 'doctor_id', 'specialization_id');
    }

    public function scopeVisible(Builder $query): Builder
    {
        // Simplified onboarding (UHC_DOCTOR_VERIFICATION off): the admin's publish is the approval. Revoked stays hidden.
        if (config('uhc.doctor_verification')) {
            $query->where('verification_status', 'verified')->where('photo_approved', true);
        } else {
            $query->where('verification_status', '!=', 'revoked');
        }

        return $query->whereNotNull('published_at')
            ->whereNotNull('photo_key')->whereNotNull('biography')->where('biography', '!=', '')
            ->where(fn ($q) => $q->whereDoesntHave('services', fn ($s) => $s->where(['enabled' => true, 'mode' => 'in_clinic']))
                ->orWhereHas('room', fn ($room) => $room->where('active', true)))
            ->whereHas('user', fn ($u) => $u->where('status', 'active')->whereNotNull('email_verified_at')->withRole(Role::Doctor))
            ->whereHas('weekly')->whereHas('services', fn ($s) => $s->where('enabled', true))
            ->whereHas('specializations', fn ($s) => $s->where('active', true));
    }
}
