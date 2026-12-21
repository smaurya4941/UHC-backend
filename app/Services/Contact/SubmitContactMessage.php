<?php

namespace App\Services\Contact;

use App\Enums\ContactMessageStatus;
use App\Enums\Permission;
use App\Exceptions\ApiException;
use App\Models\ContactMessage;
use App\Models\User;
use App\Support\Audit;
use App\Support\Idempotency;
use App\Support\Settings;
use Illuminate\Support\Facades\DB;

/**
 * The public contact-us form. Retries of one submission (same Idempotency-Key + same body) return the same
 * message; the admins are notified once. The consent version is the shared contact consent (`legal.rental_contact_consent_version`).
 */
class SubmitContactMessage
{
    public function __construct(private Idempotency $idempotency) {}

    /**
     * @param  array<string, mixed>  $in  validated ContactMessageRequest data
     * @return array{0: ContactMessage, 1: bool} the message and whether this was a replay
     */
    public function handle(array $in, ?string $key): array
    {
        $payload = array_diff_key($in, ['website' => 1]);

        return $this->idempotency->run('guest', $key, 'contact-messages.create', $payload, function () use ($in) {
            $version = Settings::get('legal.rental_contact_consent_version');
            if ($in['consent_version'] !== $version) {
                throw new ApiException(409, 'CONSENT_OUTDATED', 'The contact terms have changed. Please review them again.', details: ['consent_version' => $version]);
            }
            $message = ContactMessage::create([
                'reference' => $this->reference(),
                'name' => $in['name'], 'email' => $in['email'] ?? null, 'phone' => $in['phone'] ?? null,
                'topic' => $in['topic'], 'subject' => $in['subject'] ?? null, 'message' => $in['message'],
                'consent_at' => now(), 'consent_version' => $version, 'status' => ContactMessageStatus::New,
            ]);
            Audit::record('contact_message.received', $message, null, ['topic' => $message->topic], null, null);
            $this->notifyAdmins($message);

            return $message;
        }, fn (string $ref) => ContactMessage::where('reference', $ref)->firstOrFail());
    }

    private function notifyAdmins(ContactMessage $message): void
    {
        $ids = User::with('roleRecords')->where('status', 'active')->get()
            ->filter(fn (User $u) => $u->hasPermission(Permission::ContactManage))->pluck('id');
        if ($ids->isEmpty()) {
            return;
        }
        $now = now();
        DB::table('notification_intents')->insert($ids->map(fn ($id) => [
            'event' => 'contact.message_received', 'recipient_id' => $id, 'subject_ref' => 'contact:'.$message->reference, 'created_at' => $now,
        ])->values()->all());
    }

    private function reference(): string
    {
        for ($i = 0; $i < 10; $i++) {
            $code = 'MSG-'.now()->format('Y').'-'.str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            if (! ContactMessage::where('reference', $code)->exists()) {
                return $code;
            }
        }

        throw new \RuntimeException('Could not allocate a message reference.');
    }
}
