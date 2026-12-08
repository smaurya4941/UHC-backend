<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class AdminDoctorSummaryResource extends JsonResource
{
    public function toArray($request): array
    {
        return ['id' => (string) $this->id, 'slug' => $this->slug, 'name' => $this->legal_name, 'specializations' => $this->specializations->pluck('name'),
            'account_status' => $this->user->status->value, 'verification_status' => $this->verification_status, 'published' => (bool) $this->published_at,
            'modes' => $this->services->where('enabled', true)->pluck('mode'), 'upcoming_appointments' => 0, 'allowed_actions' => ['open'], 'blocked_reason' => (object) []];
    }
}
