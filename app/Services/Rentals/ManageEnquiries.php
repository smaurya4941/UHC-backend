<?php

namespace App\Services\Rentals;

use App\Enums\EnquiryStatus;
use App\Enums\Permission;
use App\Enums\VisitStatus;
use App\Exceptions\ApiException;
use App\Models\ClinicAllocation;
use App\Models\ClinicReservation;
use App\Models\EnquiryNote;
use App\Models\RentalEnquiry;
use App\Models\RentalVisit;
use App\Models\User;
use App\Support\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Admin lead handling: status transitions, append-only notes, follow-up, assignment and physical visits
 * (FR-ENQ-007…010, 017; Phase 2 §6.9 and §6.10). Every transition is an explicit action: no free status edit.
 * Nothing here reserves or allocates a clinic. "Allocated" is derived from allocation records.
 */
class ManageEnquiries
{
    /** Enquiry states from which a visit may be arranged (the applicant has been contacted). */
    private const VISITABLE = [EnquiryStatus::Contacted, EnquiryStatus::VisitScheduled, EnquiryStatus::UnderDiscussion];

    public function __construct(private RentalEvents $events) {}

    public function transition(User $actor, RentalEnquiry $enquiry, string $target, ?string $reason): RentalEnquiry
    {
        $to = EnquiryStatus::from($target);

        return DB::transaction(function () use ($actor, $enquiry, $to, $reason) {
            $e = $this->lock($enquiry);
            if ($to === EnquiryStatus::VisitScheduled) {
                throw new ApiException(409, 'INVALID_STATUS_TRANSITION', 'Schedule a visit to move an enquiry to "visit scheduled".');
            }
            $this->assertCan($e, $to);
            if ($to->isClosed()) {
                if (blank($reason)) {
                    throw ValidationException::withMessages(['reason' => 'Give a reason.']);
                }
                // A hold or tenancy that is still in force must be released or ended first (RULE-RENT-14, FR-ALL-009).
                $effectiveHold = ClinicReservation::where('enquiry_id', $e->id)->effective()->exists();
                $effectiveTenancy = ClinicAllocation::where('enquiry_id', $e->id)->occupying()
                    ->whereRaw('COALESCE(effective_end, ends_on) > ?', [ClinicConflicts::today()])->exists();
                if ($effectiveHold || $effectiveTenancy) {
                    throw new ApiException(409, 'COMMITMENTS_OPEN', 'Release the reservation and end or cancel the tenancy before closing this enquiry.');
                }
            }

            return $this->move($actor, $e, $to, $reason);
        });
    }

    public function addNote(User $actor, RentalEnquiry $enquiry, string $note): EnquiryNote
    {
        return DB::transaction(function () use ($actor, $enquiry, $note) {
            $e = $this->lock($enquiry);
            $n = EnquiryNote::create(['enquiry_id' => $e->id, 'actor_id' => $actor->id, 'note' => $note]);
            Audit::record('rental_enquiry.note_added', $e, null, ['note_id' => $n->id], null, $actor->id);

            return $n->setRelation('actor', $actor);
        });
    }

    /** @param array{next_follow_up_at?: string|null, assigned_to?: int|string|null} $in */
    public function setFollowUp(User $actor, RentalEnquiry $enquiry, array $in): RentalEnquiry
    {
        return DB::transaction(function () use ($actor, $enquiry, $in) {
            $e = $this->lock($enquiry);
            $before = ['next_follow_up_at' => $e->next_follow_up_at?->toIso8601String(), 'assigned_to' => $e->assigned_to];
            if (array_key_exists('next_follow_up_at', $in)) {
                $e->next_follow_up_at = $in['next_follow_up_at'];
            }
            if (array_key_exists('assigned_to', $in)) {
                $assignee = $in['assigned_to'] === null ? null : User::find($in['assigned_to']);
                if ($in['assigned_to'] !== null && (! $assignee || ! $assignee->isActive() || ! $assignee->hasPermission(Permission::RentalsManage))) {
                    throw ValidationException::withMessages(['assigned_to' => 'Choose an active staff member who manages rentals.']);
                }
                $e->assigned_to = $assignee?->id;
            }
            $e->save();
            Audit::record('rental_enquiry.follow_up_set', $e, $before, ['next_follow_up_at' => $e->next_follow_up_at?->toIso8601String(), 'assigned_to' => $e->assigned_to], null, $actor->id);

            return $e;
        });
    }

    // ------------------------------------------------------------------ visits

    /** @param array{scheduled_at: string, assigned_to?: int|string|null, notes?: string|null, clinic_id?: int|string|null} $in */
    public function scheduleVisit(User $actor, RentalEnquiry $enquiry, array $in): RentalVisit
    {
        return DB::transaction(function () use ($actor, $enquiry, $in) {
            $e = $this->lock($enquiry);
            $this->assertVisitable($e);
            $at = $this->futureTime($in['scheduled_at']);
            $visit = RentalVisit::create([
                'enquiry_id' => $e->id, 'clinic_id' => $in['clinic_id'] ?? $e->clinic_id, 'scheduled_at' => $at,
                'status' => VisitStatus::Scheduled, 'assigned_to' => $this->assignee($in['assigned_to'] ?? null), 'notes' => $in['notes'] ?? null,
            ]);
            $this->afterScheduled($actor, $e);
            Audit::record('rental_visit.scheduled', $visit, null, ['scheduled_at' => $at->toIso8601String(), 'enquiry_id' => $e->id], null, $actor->id);

            return $visit;
        });
    }

    /** @param array{scheduled_at?: string, assigned_to?: int|string|null, notes?: string|null, reason?: string|null} $in */
    public function transitionVisit(User $actor, RentalVisit $visit, string $target, array $in): RentalVisit
    {
        $to = VisitStatus::from($target);

        return DB::transaction(function () use ($actor, $visit, $to, $in) {
            $e = $this->lock(RentalEnquiry::findOrFail($visit->enquiry_id));
            $v = RentalVisit::whereKey($visit->id)->lockForUpdate()->firstOrFail();
            $from = $v->status;
            $reason = isset($in['reason']) && trim((string) $in['reason']) !== '' ? trim($in['reason']) : null;
            $ok = match ($to) {
                VisitStatus::Scheduled => $from->isOpen(),   // requested → scheduled, scheduled → scheduled (reschedule)
                VisitStatus::Cancelled => $from->isOpen(),
                VisitStatus::Completed, VisitStatus::NoShow => $from === VisitStatus::Scheduled,
                default => false,
            };
            if (! $ok) {
                throw new ApiException(409, 'INVALID_STATUS_TRANSITION', 'That change is not allowed for this visit.');
            }
            $before = ['status' => $from->value, 'scheduled_at' => $v->scheduled_at?->toIso8601String()];
            if ($to === VisitStatus::Scheduled) {
                $this->assertVisitable($e);
                $v->scheduled_at = $this->futureTime($in['scheduled_at'] ?? null);
                $this->afterScheduled($actor, $e);
            } elseif ($to === VisitStatus::Cancelled) {
                if ($reason === null) {
                    throw ValidationException::withMessages(['reason' => 'Give a reason.']);
                }
            } elseif ($v->scheduled_at->isFuture()) {
                throw new ApiException(409, 'INVALID_STATUS_TRANSITION', 'The visit time has not passed yet.');
            }
            if (array_key_exists('assigned_to', $in)) {
                $v->assigned_to = $this->assignee($in['assigned_to']);
            }
            if (array_key_exists('notes', $in)) {
                $v->notes = $in['notes'];
            }
            $v->status = $to;
            $v->save();
            // The audit row keeps the earlier date, so a reschedule never loses history (FR-ENQ-009).
            Audit::record($from === VisitStatus::Scheduled && $to === VisitStatus::Scheduled ? 'rental_visit.rescheduled' : 'rental_visit.'.$to->value, $v, $before,
                ['status' => $to->value, 'scheduled_at' => $v->scheduled_at?->toIso8601String()], $reason, $actor->id);

            return $v;
        });
    }

    // ------------------------------------------------------------------ internals

    private function lock(RentalEnquiry $enquiry): RentalEnquiry
    {
        return RentalEnquiry::whereKey($enquiry->id)->lockForUpdate()->firstOrFail();
    }

    private function assertCan(RentalEnquiry $e, EnquiryStatus $to): void
    {
        if (! in_array($to, $e->status->next(), true)) {
            throw new ApiException(409, 'INVALID_STATUS_TRANSITION', "An enquiry that is {$e->status->value} cannot move to {$to->value}.");
        }
    }

    private function assertVisitable(RentalEnquiry $e): void
    {
        if (! in_array($e->status, self::VISITABLE, true)) {
            throw new ApiException(409, 'INVALID_STATUS_TRANSITION', $e->status === EnquiryStatus::New
                ? 'Record that you contacted the applicant before arranging a visit.' : 'A visit cannot be arranged for this enquiry now.');
        }
    }

    private function afterScheduled(User $actor, RentalEnquiry $e): void
    {
        if ($e->status !== EnquiryStatus::VisitScheduled) {
            $this->move($actor, $e, EnquiryStatus::VisitScheduled, null);
        }
    }

    private function move(User $actor, RentalEnquiry $e, EnquiryStatus $to, ?string $reason): RentalEnquiry
    {
        $from = $e->status;
        $e->status = $to;
        $e->version++;
        $e->save();
        Audit::record('rental_enquiry.'.$to->value, $e, ['status' => $from->value], ['status' => $to->value], $reason, $actor->id);

        return $e;
    }

    private function futureTime(?string $value): CarbonImmutable
    {
        $at = $value ? CarbonImmutable::parse($value)->utc() : null;
        if (! $at || $at->lte(now())) {
            throw ValidationException::withMessages(['scheduled_at' => 'Choose a date and time in the future.']);
        }

        return $at;
    }

    private function assignee(int|string|null $id): ?int
    {
        if ($id === null) {
            return null;
        }
        $u = User::find($id);
        if (! $u || ! $u->isActive() || ! $u->hasPermission(Permission::RentalsManage)) {
            throw ValidationException::withMessages(['assigned_to' => 'Choose an active staff member who manages rentals.']);
        }

        return $u->id;
    }
}
