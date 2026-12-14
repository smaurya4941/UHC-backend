<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The video-call URL of one online appointment. The URL is encrypted at rest and hidden from
 * serialization: it must never reach a list, a log, an audit row or a notification (FR-VID).
 */
class MeetingLink extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['url'];

    protected function casts(): array
    {
        return [
            'url' => 'encrypted',
            'extended_until' => 'datetime',
            'revoked_at' => 'datetime',
            'reconfirm_needed' => 'boolean',
        ];
    }

    public function appointment(): BelongsTo
    {
        return $this->belongsTo(Appointment::class);
    }

    public function isUsable(): bool
    {
        return $this->revoked_at === null;
    }
}
