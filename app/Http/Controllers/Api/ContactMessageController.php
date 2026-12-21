<?php

namespace App\Http\Controllers\Api;

use App\Enums\ContactMessageStatus;
use App\Exceptions\ApiException;
use App\Http\Requests\Contact\ContactMessageRequest;
use App\Models\ContactMessage;
use App\Services\Contact\SubmitContactMessage;
use App\Support\Audit;
use App\Support\Idempotency;
use App\Support\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;

/** Contact-us messages: the public form, and the admin inbox (`contact.manage`). */
class ContactMessageController
{
    /** POST /contact-messages (guest). Needs an Idempotency-Key. Hourly cap per IP counts accepted messages only. */
    public function store(ContactMessageRequest $r, SubmitContactMessage $service): JsonResponse
    {
        $key = 'contact-message-hour:'.$r->ip();
        if (RateLimiter::tooManyAttempts($key, (int) Settings::get('contact.message_rate_per_hour'))) {
            throw new ApiException(429, 'TOO_MANY_REQUESTS', 'Too many messages from this connection. Please try again later or call us.');
        }
        // Honeypot filled: pretend success, store nothing, but count it.
        if (filled($r->input('website'))) {
            RateLimiter::hit($key, 3600);

            return response()->json(['data' => ['reference' => 'MSG-'.now()->format('Y').'-000000', 'message' => 'Thank you. Your message has been received.']], 201);
        }
        [$message, $replayed] = $service->handle($r->validated(), $r->header(Idempotency::HEADER));
        if (! $replayed) {
            RateLimiter::hit($key, 3600);
        }

        return response()->json(['data' => [
            'reference' => $message->reference, 'message' => 'Thank you. Your message has been received. Our team will get back to you.',
        ]], $replayed ? 200 : 201);
    }

    /** GET /admin/contact-messages: newest first; filters `status`, `topic`, `q` (name, email, phone, reference). */
    public function index(Request $r): JsonResponse
    {
        $r->validate([
            'status' => ['nullable', Rule::enum(ContactMessageStatus::class)], 'topic' => ['nullable', Rule::in(ContactMessage::TOPICS)],
            'q' => 'nullable|string|max:150', 'page' => 'integer|min:1', 'per_page' => 'integer|between:1,100',
        ]);
        $q = ContactMessage::with('handler')->orderByDesc('created_at')->orderByDesc('id');
        if ($status = $r->query('status')) {
            $q->where('status', $status);
        }
        if ($topic = $r->query('topic')) {
            $q->where('topic', $topic);
        }
        if ($term = $r->query('q')) {
            $q->where(fn ($q) => $q->where('name', 'like', '%'.$term.'%')->orWhere('email', 'like', '%'.$term.'%')
                ->orWhere('phone', 'like', '%'.$term.'%')->orWhere('reference', $term));
        }
        $p = $q->paginate($r->integer('per_page', 20));

        return response()->json([
            'data' => collect($p->items())->map(fn (ContactMessage $m) => $this->shape($m)),
            'meta' => [
                'page' => $p->currentPage(), 'per_page' => $p->perPage(), 'total' => $p->total(),
                'counts' => ContactMessage::select('status', DB::raw('count(*) as n'))->groupBy('status')->pluck('n', 'status'),
            ],
        ]);
    }

    /** PATCH /admin/contact-messages/{id}: change status and/or the private admin note. */
    public function update(Request $r, int $id): JsonResponse
    {
        $data = $r->validate([
            'status' => ['sometimes', 'required', Rule::enum(ContactMessageStatus::class)],
            'admin_note' => 'sometimes|nullable|string|max:2000',
        ]);
        $m = DB::transaction(function () use ($r, $id, $data) {
            $m = ContactMessage::lockForUpdate()->findOrFail($id);
            $before = ['status' => $m->status->value, 'note_changed' => false];
            if (array_key_exists('status', $data)) {
                $m->status = ContactMessageStatus::from($data['status']);
            }
            if (array_key_exists('admin_note', $data)) {
                $m->admin_note = $data['admin_note'];
            }
            if ($m->isDirty()) {
                $m->handled_by = $r->user()->id;
                $m->handled_at = now();
                $noteChanged = $m->isDirty('admin_note');
                $m->save();
                // The note text and the sender's details stay out of the audit row.
                Audit::record('contact_message.updated', $m, $before, ['status' => $m->status->value, 'note_changed' => $noteChanged]);
            }

            return $m;
        });

        return response()->json(['data' => $this->shape($m->load('handler'))]);
    }

    /** @return array<string, mixed> */
    private function shape(ContactMessage $m): array
    {
        return [
            'id' => (string) $m->id, 'reference' => $m->reference, 'name' => $m->name, 'email' => $m->email, 'phone' => $m->phone,
            'topic' => $m->topic, 'subject' => $m->subject, 'message' => $m->message, 'status' => $m->status->value,
            'admin_note' => $m->admin_note, 'handled_by' => $m->handler?->name, 'handled_at' => $m->handled_at?->toIso8601String(),
            'created_at' => $m->created_at->toIso8601String(),
        ];
    }
}
