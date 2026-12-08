<?php

namespace App\Support;

use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Request;
use Illuminate\Support\Str;

/**
 * Records security and business events (Phase 4 §12). Pass only SAFE values:
 * never passwords, tokens, MFA secrets, recovery codes, meeting URLs or clinical content.
 *
 *   Audit::record('user.suspended', $user, ['status' => 'active'], ['status' => 'suspended'], 'Duplicate account');
 *
 * Call it inside the same DB::transaction as the change it describes, so both commit or neither.
 */
class Audit
{
    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    public static function record(
        string $action,
        ?Model $entity = null,
        ?array $before = null,
        ?array $after = null,
        ?string $reason = null,
        ?int $actorId = null,
    ): AuditLog {
        return AuditLog::create([
            'actor_id' => $actorId ?? Auth::id(),
            'action' => $action,
            'entity_type' => $entity?->getMorphClass(),
            'entity_id' => $entity?->getKey() !== null ? (string) $entity->getKey() : null,
            'before_safe' => $before,
            'after_safe' => $after,
            'reason' => $reason !== null ? Str::limit($reason, 500, '') : null,
            'request_id' => RequestId::current(),
            'ip_address' => app()->runningInConsole() ? null : Request::ip(),
            'user_agent' => app()->runningInConsole() ? 'console' : Str::limit((string) Request::userAgent(), 250, ''),
        ]);
    }
}
