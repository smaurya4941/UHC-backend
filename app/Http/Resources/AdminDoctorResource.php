<?php

namespace App\Http\Resources;

use App\Models\AuditLog;

class AdminDoctorResource extends OwnDoctorResource
{
    protected function actions(): array
    {
        return ['edit', 'upload', 'verify', 'reject', 'revoke', 'publish', 'unpublish', 'location', 'specializations', 'schedule', 'approve_photo', 'download'];
    }

    public function toArray($request): array
    {
        return [...parent::toArray($request), 'email' => $this->user->email, 'user_id' => (string) $this->user_id,
            'history' => AuditLog::where('entity_type', $this->resource->getMorphClass())->where('entity_id', (string) $this->id)->latest('id')->limit(50)->get(['action', 'reason', 'created_at'])];
    }
}
