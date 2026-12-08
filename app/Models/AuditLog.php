<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Append-only. Never update or delete audit rows from application code.
 * Write through App\Support\Audit::record(), which fills actor, request id, IP and agent.
 */
class AuditLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'actor_id', 'action', 'entity_type', 'entity_id', 'before_safe', 'after_safe',
        'reason', 'request_id', 'ip_address', 'user_agent',
    ];

    protected function casts(): array
    {
        return [
            'before_safe' => 'array',
            'after_safe' => 'array',
        ];
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
