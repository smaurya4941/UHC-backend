<?php

namespace App\Services\Rentals;

use App\Enums\EnquiryStatus;
use App\Enums\VisitStatus;
use App\Exceptions\ApiException;
use App\Models\Clinic;
use App\Models\RentalEnquiry;
use App\Models\RentalVisit;
use App\Support\Audit;
use App\Support\Idempotency;
use App\Support\Settings;
use Illuminate\Validation\ValidationException;

/**
 * The public, no-login rental enquiry (FR-ENQ-001…006, 011, 012, 016; US-17).
 *
 * - An enquiry holds nothing: it never reserves a clinic or changes occupancy.
 * - Retries of one submission (same Idempotency-Key + same body) return the SAME reference with 200;
 *   a new, separate enquiry gets a new key. Several enquiries for one clinic are fine (FR-ENQ-011).
 * - The reference is a readable code, not a credential: there is no public lookup (FR-ENQ-013).
 */
class SubmitEnquiry
{
    public function __construct(private Idempotency $idempotency, private RentalEvents $events) {}

    /**
     * @param  array<string, mixed>  $in  validated PublicEnquiryRequest data
     * @return array{0: RentalEnquiry, 1: bool} the enquiry and whether this was a replay
     */
    public function handle(array $in, ?string $key): array
    {
        $payload = array_diff_key($in, ['website' => 1]);

        return $this->idempotency->run('guest', $key, 'rental-enquiries.create', $payload, function () use ($in) {
            $version = Settings::get('legal.rental_contact_consent_version');
            if ($in['consent_version'] !== $version) {
                throw new ApiException(409, 'CONSENT_OUTDATED', 'The contact terms have changed. Please review them again.', details: ['consent_version' => $version]);
            }
            $clinic = null;
            if (! empty($in['clinic_id'])) {
                // Only clinics the public can see may be named (a hidden room is not confirmed to exist).
                $clinic = Clinic::public()->whereKey($in['clinic_id'])->first();
                if (! $clinic) {
                    throw ValidationException::withMessages(['clinic_id' => 'Choose a clinic from the list, or describe what you need.']);
                }
            } elseif (blank($in['requirements'] ?? null)) {
                throw ValidationException::withMessages(['requirements' => 'Tell us what you are looking for, or choose a clinic.']);
            }
            $now = now();
            $enquiry = RentalEnquiry::create([
                'reference' => $this->reference(),
                'clinic_id' => $clinic?->id,
                'name' => $in['name'], 'phone' => $in['phone'], 'email' => $in['email'] ?? null,
                'specialty' => $in['specialty'], 'requirements' => $in['requirements'] ?? null,
                'budget_minor' => $in['budget_minor'] ?? null, 'move_in' => $in['move_in'] ?? null,
                'preferred_visit' => $in['preferred_visit'] ?? null,
                'consent_at' => $now, 'consent_version' => $version, 'status' => EnquiryStatus::New,
            ]);
            if ($enquiry->preferred_visit) {
                RentalVisit::create(['enquiry_id' => $enquiry->id, 'clinic_id' => $clinic?->id, 'requested_at' => $enquiry->preferred_visit, 'status' => VisitStatus::Requested]);
            }
            // Contact details stay out of the audit trail: the entity id is enough to find the record.
            Audit::record('rental_enquiry.submitted', $enquiry, null, ['status' => 'new', 'clinic_id' => $clinic?->id], null, null);
            $this->events->notifyStaff('rental.enquiry_received', 'enquiry:'.$enquiry->reference);

            return $enquiry;
        }, fn (string $ref) => RentalEnquiry::where('reference', $ref)->firstOrFail());
    }

    private function reference(): string
    {
        for ($i = 0; $i < 10; $i++) {
            $code = 'ENQ-'.now()->format('Y').'-'.str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            if (! RentalEnquiry::where('reference', $code)->exists()) {
                return $code;
            }
        }

        throw new \RuntimeException('Could not allocate an enquiry reference.');
    }
}
