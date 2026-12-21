<?php

namespace App\Http\Resources;

use App\Policies\DoctorProfilePolicy;
use App\Services\Appointments\ScheduleCommitments;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\DB;

class OwnDoctorResource extends JsonResource
{
    protected function actions(): array
    {
        return ['edit', 'upload', 'submit', 'schedule'];
    }

    public function toArray($request): array
    {
        $allowed = [];
        $blocked = [];
        foreach ($this->actions() as $action) {
            $reason = app(DoctorProfilePolicy::class)->block($request->user(), $this->resource, $action);
            if ($reason) {
                $blocked[$action] = $reason;
            } else {
                $allowed[] = $action;
            }
        }

        return [...(new PublicDoctorResource($this->resource))->resolve($request), 'version' => (int) $this->version, 'account_status' => $this->user->status->value,
            'registration_number' => $this->registration_number, 'council' => $this->council, 'verification_status' => $this->verification_status, 'published' => (bool) $this->published_at, 'review_reason' => $this->review_reason,
            'photo_pending' => (bool) $this->photo_key && ! $this->photo_approved, 'has_photo' => (bool) $this->photo_key,
            'specialization_ids' => $this->specializations->pluck('id')->map(fn ($id) => (string) $id), 'language_ids' => $this->languages->pluck('id')->map(fn ($id) => (string) $id),
            'room_id' => $this->consultation_room_id ? (string) $this->consultation_room_id : null,
            'location' => $this->room?->name,
            'configured_services' => $this->services->map(fn ($s) => ['mode' => $s->mode, 'enabled' => (bool) $s->enabled, 'fee_minor' => (int) $s->fee_minor, 'duration_minutes' => (int) $s->duration_minutes]),
            'documents' => $this->documents->map(fn ($doc) => ['id' => (string) $doc->id, 'kind' => $doc->kind, 'scan_status' => $doc->scan_status, 'uploaded_at' => $doc->created_at, 'allowed_actions' => in_array('download', $allowed) ? ['download'] : []]),
            'weekly' => $this->weekly()->orderBy('weekday')->orderBy('starts_at')->get(['weekday', 'starts_at', 'ends_at', 'allows_online', 'allows_in_clinic']),
            'exceptions' => $this->exceptions->map(fn ($e) => ['date' => $e->local_date, 'reason' => $e->reason, 'intervals' => DB::table('exception_intervals')->where('exception_id', $e->id)->orderBy('starts_at')->get(['starts_at', 'ends_at', 'allows_online', 'allows_in_clinic'])]),
            'review_list' => app(ScheduleCommitments::class)->reviewList($this->resource), 'allowed_actions' => $allowed, 'blocked_reason' => (object) $blocked];
    }
}
