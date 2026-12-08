<?php

namespace App\Models;

use App\Enums\ConsentPurpose;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Append-only evidence that someone accepted a versioned text. Never update or delete.
 */
class Consent extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'user_id', 'patient_profile_id', 'purpose', 'version', 'accepted_at', 'actor_id', 'ip_address',
    ];

    protected function casts(): array
    {
        return [
            'purpose' => ConsentPurpose::class,
            'accepted_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
