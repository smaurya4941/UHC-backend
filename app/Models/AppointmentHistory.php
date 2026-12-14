<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Append-only lifecycle event (FR-APT-017). Never update or delete. */
class AppointmentHistory extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'appointment_history';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'old_starts_at' => 'datetime',
            'old_ends_at' => 'datetime',
            'new_starts_at' => 'datetime',
            'new_ends_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
