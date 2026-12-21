<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class PublicDoctorResource extends JsonResource
{
    public function toArray($request): array
    {
        return ['id' => (string) $this->id, 'slug' => $this->slug, 'name' => $this->legal_name, 'biography' => $this->biography, 'qualifications' => $this->qualifications, 'experience_years' => $this->experience_years, 'registration_number' => $this->registration_number, 'council' => $this->council,
            'photo_url' => ($this->photo_approved || ! config('uhc.doctor_verification')) && $this->photo_key ? '/api/v1/doctors/'.$this->slug.'/photo' : null,
            'specializations' => $this->specializations->where('active', true)->pluck('name')->values(), 'languages' => $this->languages->pluck('name'),
            'services' => $this->services->where('enabled', true)->values()->map(fn ($s) => ['mode' => $s->mode, 'fee_minor' => (int) $s->fee_minor, 'duration_minutes' => (int) $s->duration_minutes]),
            'location' => $this->services->where('enabled', true)->contains('mode', 'in_clinic') ? $this->room?->name : null,
            'allowed_actions' => ['view_slots', 'book'], 'blocked_reason' => (object) []];
    }
}
