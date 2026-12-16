<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Read-only audit viewer (permission audit.view). Rows are append-only; nothing here writes. */
class AuditLogController extends Controller
{
    /** GET /admin/audit-logs?action=&entity_type=&entity_id=&actor=&from=&to=&page=&per_page= */
    public function index(Request $r): JsonResponse
    {
        $in = $r->validate([
            'action' => 'nullable|string|max:80', 'entity_type' => 'nullable|string|max:60', 'entity_id' => 'nullable|string|max:64',
            'actor' => 'nullable|string|max:100', 'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d|after_or_equal:from',
            'page' => 'integer|min:1', 'per_page' => 'integer|between:1,100',
        ]);
        $tz = config('uhc.business_timezone');
        $like = fn (string $v) => str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $v).'%';

        $q = AuditLog::with('actor:id,name,email')
            ->when($in['action'] ?? null, fn ($q, $v) => $q->where('action', 'like', $like($v)))
            ->when($in['entity_type'] ?? null, fn ($q, $v) => $q->where('entity_type', $v))
            ->when($in['entity_id'] ?? null, fn ($q, $v) => $q->where('entity_id', $v))
            ->when($in['actor'] ?? null, fn ($q, $v) => $q->whereHas('actor', fn ($a) => $a->where('email', 'like', $like($v))->orWhere('name', 'like', '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $v).'%')))
            ->when($in['from'] ?? null, fn ($q, $v) => $q->where('created_at', '>=', Carbon::parse($v, $tz)->startOfDay()->utc()))
            ->when($in['to'] ?? null, fn ($q, $v) => $q->where('created_at', '<', Carbon::parse($v, $tz)->addDay()->startOfDay()->utc()));

        $page = $q->orderByDesc('id')->paginate($r->integer('per_page', 25));

        return response()->json([
            'data' => collect($page->items())->map(fn (AuditLog $a) => [
                'id' => (string) $a->id,
                'action' => $a->action,
                'entity_type' => $a->entity_type,
                'entity_id' => $a->entity_id,
                'actor' => $a->actor ? ['id' => (string) $a->actor->id, 'name' => $a->actor->name, 'email' => $a->actor->email] : null,
                'before' => $a->before_safe,
                'after' => $a->after_safe,
                'reason' => $a->reason,
                'request_id' => $a->request_id,
                'ip_address' => $a->ip_address,
                'created_at' => $a->created_at?->toIso8601String(),
            ])->values(),
            'meta' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    /** GET /admin/audit-logs/facets: distinct actions and entity types for the filter drop-downs. */
    public function facets(): JsonResponse
    {
        return response()->json(['data' => [
            'actions' => AuditLog::query()->distinct()->orderBy('action')->limit(300)->pluck('action'),
            'entity_types' => AuditLog::query()->whereNotNull('entity_type')->distinct()->orderBy('entity_type')->pluck('entity_type'),
        ]]);
    }
}
