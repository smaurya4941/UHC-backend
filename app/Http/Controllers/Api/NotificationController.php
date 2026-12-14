<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ApiException;
use App\Models\AppNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The signed-in user's own in-app notifications (Phase 8). Another user's id is a 404. */
class NotificationController
{
    public function index(Request $r): JsonResponse
    {
        $r->validate(['unread' => 'nullable|boolean', 'page' => 'integer|min:1', 'per_page' => 'integer|between:1,100']);
        $q = AppNotification::where('user_id', $r->user()->id)->orderByDesc('created_at')->orderByDesc('id');
        if ($r->boolean('unread')) {
            $q->whereNull('read_at');
        }
        $page = $q->paginate($r->integer('per_page', 20));

        return response()->json([
            'data' => collect($page->items())->map(fn (AppNotification $n) => $this->shape($n))->values(),
            'meta' => [
                'page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(),
                'unread' => AppNotification::where('user_id', $r->user()->id)->whereNull('read_at')->count(),
            ],
        ]);
    }

    public function read(Request $r, string $id): JsonResponse
    {
        $n = AppNotification::where('user_id', $r->user()->id)->whereKey($id)->first();
        if (! $n) {
            throw new ApiException(404, 'NOT_FOUND', 'Notification not found.');
        }
        $n->read_at ??= now();
        $n->save();

        return response()->json(['data' => $this->shape($n)]);
    }

    public function readAll(Request $r): JsonResponse
    {
        $count = AppNotification::where('user_id', $r->user()->id)->whereNull('read_at')->update(['read_at' => now()]);

        return response()->json(['data' => ['marked' => $count]]);
    }

    /** @return array<string, mixed> */
    private function shape(AppNotification $n): array
    {
        return ['id' => $n->id, 'event' => $n->event, 'title' => $n->title, 'body' => $n->body, 'link' => $n->link,
            'read' => $n->read_at !== null, 'created_at' => $n->created_at->toIso8601String()];
    }
}
