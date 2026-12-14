<?php

namespace App\Models;

use App\Enums\RescheduleStatus;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A patient's (or staff member's) request to move a confirmed appointment (FRD §6.5).
 * The target time is NOT held until approval. A pending request is treated as expired
 * once `now >= expires_at`, whether or not the cleanup job has run.
 */
class RescheduleRequest extends Model
{
    protected $guarded = ['id', 'pending_marker'];

    protected function casts(): array
    {
        return [
            'status' => RescheduleStatus::class,
            'target_starts_at' => 'datetime',
            'target_ends_at' => 'datetime',
            'expires_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    public function appointment(): BelongsTo
    {
        return $this->belongsTo(Appointment::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function effectiveStatus(?CarbonInterface $now = null): RescheduleStatus
    {
        return $this->status === RescheduleStatus::Pending && $this->expires_at->lte($now ?? now())
            ? RescheduleStatus::Expired
            : $this->status;
    }
}
