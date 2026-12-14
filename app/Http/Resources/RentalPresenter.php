<?php

namespace App\Http\Resources;

use App\Enums\AllocationStatus;
use App\Models\Building;
use App\Models\Clinic;
use App\Models\ClinicAllocation;
use App\Models\ClinicBlock;
use App\Models\ClinicImage;
use App\Models\ClinicReservation;
use App\Models\EnquiryNote;
use App\Models\Facility;
use App\Models\Floor;
use App\Models\RentalEnquiry;
use App\Models\RentalVisit;
use App\Models\Tenant;

/**
 * Output shapes for the Rent a Clinic API. IDs are strings, money is integer paise, rental dates are
 * YYYY-MM-DD, business times are ISO 8601 UTC.
 *
 * PUBLIC shapes (clinicPublic) are separate from ADMIN shapes on purpose: they never carry the deposit,
 * a hidden rent, internal notes, storage keys, tenant identity or agreement terms (FR-CLN-017).
 * Callers must eager-load the relations each method reads (lazy loading is disabled outside production).
 */
class RentalPresenter
{
    private static function iso($value): ?string
    {
        return $value?->toIso8601String();
    }

    public static function building(Building $b): array
    {
        return ['id' => (string) $b->id, 'name' => $b->name, 'address' => $b->address, 'active' => $b->active];
    }

    public static function floor(Floor $f): array
    {
        return ['id' => (string) $f->id, 'building_id' => (string) $f->building_id, 'number' => $f->number, 'label' => $f->label];
    }

    public static function facility(Facility $f): array
    {
        return ['id' => (string) $f->id, 'name' => $f->name, 'icon' => $f->icon, 'active' => $f->active];
    }

    /** @param array{status: string, available_from: string|null}|null $display */
    public static function clinicPublic(Clinic $c, ?array $display = null, ?bool $periodFree = null): array
    {
        $out = [
            'id' => (string) $c->id,
            'slug' => $c->slug,
            'title' => $c->title,
            'room_number' => $c->room_number,
            'floor' => $c->floor->label,
            'floor_number' => $c->floor->number,
            'building' => ['name' => $c->building->name, 'address' => $c->building->address],
            'area_sqft' => $c->area_sqft,
            'furnishing' => $c->furnishing,
            'description' => $c->description,
            'facilities' => $c->facilities->where('active', true)->map(fn ($f) => ['id' => (string) $f->id, 'name' => $f->name, 'icon' => $f->icon])->values(),
            'specialties' => $c->specializations->map(fn ($s) => ['slug' => $s->slug, 'name' => $s->name])->values(),
            'images' => $c->images->map(fn ($i) => ['id' => (string) $i->id, 'url' => "/api/v1/clinics/{$c->slug}/images/{$i->id}", 'alt' => $i->alt_text])->values(),
            // A hidden price is "Price on enquiry": the number itself is never sent (FR-CLN-014).
            'show_price' => $c->show_price,
            'rent_minor' => $c->show_price ? $c->rent_minor : null,
            'currency' => 'INR',
            'availability' => $display ?? ['status' => 'unknown', 'available_from' => null],
        ];
        if ($periodFree !== null) {
            $out['period_free'] = $periodFree;
        }

        return $out;
    }

    /** @param array{status: string, available_from: string|null}|null $display */
    public static function clinicAdmin(Clinic $c, ?array $display = null): array
    {
        return [
            'id' => (string) $c->id,
            'slug' => $c->slug,
            'title' => $c->title,
            'building' => ['id' => (string) $c->building_id, 'name' => $c->building->name],
            'floor' => ['id' => (string) $c->floor_id, 'label' => $c->floor->label, 'number' => $c->floor->number],
            'room_number' => $c->room_number,
            'area_sqft' => $c->area_sqft,
            'description' => $c->description,
            'furnishing' => $c->furnishing,
            'operational_status' => $c->operational_status->value,
            'published' => $c->published,
            'show_price' => $c->show_price,
            'rent_minor' => $c->rent_minor,
            'deposit_minor' => $c->deposit_minor,
            'available_from' => $c->available_from,
            'internal_notes' => $c->internal_notes,
            'consultation_room_id' => $c->consultation_room_id ? (string) $c->consultation_room_id : null,
            'version' => $c->version,
            'facility_ids' => $c->facilities->pluck('id')->map(fn ($i) => (string) $i)->values(),
            'specialization_ids' => $c->specializations->pluck('id')->map(fn ($i) => (string) $i)->values(),
            'images' => $c->images->map(fn ($i) => self::image($i))->values(),
            'availability' => $display,
        ];
    }

    public static function image(ClinicImage $i): array
    {
        return ['id' => (string) $i->id, 'url' => "/api/v1/admin/clinic-images/{$i->id}/file", 'alt' => $i->alt_text, 'sort_order' => $i->sort_order];
    }

    public static function block(ClinicBlock $b): array
    {
        return ['id' => (string) $b->id, 'clinic_id' => (string) $b->clinic_id, 'starts_on' => $b->starts_on, 'ends_on' => $b->ends_on,
            'reason' => $b->reason, 'emergency' => $b->emergency, 'released_at' => self::iso($b->released_at)];
    }

    public static function enquiry(RentalEnquiry $e, bool $detail = false): array
    {
        $out = [
            'id' => (string) $e->id,
            'reference' => $e->reference,
            'status' => $e->status->value,
            'name' => $e->name,
            'phone' => $e->phone,
            'email' => $e->email,
            'specialty' => $e->specialty,
            'requirements' => $e->requirements,
            'budget_minor' => $e->budget_minor,
            'move_in' => $e->move_in,
            'preferred_visit' => self::iso($e->preferred_visit),
            'next_follow_up_at' => self::iso($e->next_follow_up_at),
            'assigned_to' => $e->assignee ? ['id' => (string) $e->assignee->id, 'name' => $e->assignee->name] : null,
            'clinic' => $e->clinic ? ['id' => (string) $e->clinic->id, 'title' => $e->clinic->title, 'room_number' => $e->clinic->room_number] : null,
            'consent_version' => $e->consent_version,
            'consent_at' => self::iso($e->consent_at),
            'created_at' => self::iso($e->created_at),
            'version' => $e->version,
        ];
        if ($detail) {
            $today = now(config('uhc.business_timezone'))->toDateString();
            $out['notes'] = $e->notes->map(fn ($n) => self::note($n))->values();
            $out['visits'] = $e->visits->map(fn ($v) => self::visit($v))->values();
            $out['reservations'] = $e->reservations->map(fn ($r) => self::reservation($r))->values();
            $out['allocations'] = $e->allocations->map(fn ($a) => self::allocation($a))->values();
            // Derived badge (never a stored enquiry status): a tenancy exists and has not ended.
            $out['allocated'] = $e->allocations->contains(fn ($a) => $a->status !== AllocationStatus::Cancelled && $a->occupiedUntil() > $today);
        }

        return $out;
    }

    public static function note(EnquiryNote $n): array
    {
        return ['id' => (string) $n->id, 'note' => $n->note, 'author' => $n->actor?->name, 'created_at' => self::iso($n->created_at)];
    }

    public static function visit(RentalVisit $v): array
    {
        return [
            'id' => (string) $v->id,
            'enquiry_id' => (string) $v->enquiry_id,
            'status' => $v->status->value,
            'requested_at' => self::iso($v->requested_at),
            'scheduled_at' => self::iso($v->scheduled_at),
            'clinic' => $v->relationLoaded('clinic') && $v->clinic ? ['id' => (string) $v->clinic->id, 'title' => $v->clinic->title, 'room_number' => $v->clinic->room_number] : null,
            'assigned_to' => $v->relationLoaded('assignee') && $v->assignee ? ['id' => (string) $v->assignee->id, 'name' => $v->assignee->name] : null,
            'notes' => $v->notes,
            'enquiry' => $v->relationLoaded('enquiry') ? ['reference' => $v->enquiry->reference, 'name' => $v->enquiry->name, 'phone' => $v->enquiry->phone] : null,
        ];
    }

    public static function tenant(Tenant $t): array
    {
        return ['id' => (string) $t->id, 'name' => $t->name, 'phone' => $t->phone, 'email' => $t->email,
            'user_id' => $t->user_id ? (string) $t->user_id : null, 'verified' => $t->isVerified(), 'verified_at' => self::iso($t->verified_at),
            'verification_reference' => $t->verification_reference, 'created_at' => self::iso($t->created_at)];
    }

    public static function reservation(ClinicReservation $r): array
    {
        return [
            'id' => (string) $r->id,
            'clinic_id' => (string) $r->clinic_id,
            'enquiry_id' => (string) $r->enquiry_id,
            'starts_on' => $r->starts_on,
            'ends_on' => $r->ends_on,
            'expires_at' => self::iso($r->expires_at),
            // Date-aware: a lapsed hold reads "expired" even before the scheduler stores it.
            'status' => $r->effectiveStatus()->value,
            'reason' => $r->reason,
            'clinic' => $r->relationLoaded('clinic') ? ['title' => $r->clinic->title, 'room_number' => $r->clinic->room_number] : null,
            'enquiry' => $r->relationLoaded('enquiry') ? ['reference' => $r->enquiry->reference, 'name' => $r->enquiry->name] : null,
        ];
    }

    public static function allocation(ClinicAllocation $a): array
    {
        return [
            'id' => (string) $a->id,
            'clinic_id' => (string) $a->clinic_id,
            'tenant_id' => (string) $a->tenant_id,
            'enquiry_id' => $a->enquiry_id ? (string) $a->enquiry_id : null,
            'reservation_id' => $a->reservation_id ? (string) $a->reservation_id : null,
            'starts_on' => $a->starts_on,
            // [starts_on, ends_on): ends_on is the first free day. last_day is the inclusive date people say aloud.
            'ends_on' => $a->ends_on,
            'last_day' => \Carbon\CarbonImmutable::parse($a->occupiedUntil())->subDay()->toDateString(),
            'effective_end' => $a->effective_end,
            'status' => $a->effectiveStatus()->value,
            'rent_minor' => $a->rent_minor,
            'deposit_minor' => $a->deposit_minor,
            'inclusions' => $a->inclusions,
            'agreement_reference' => $a->agreement_reference,
            'agreement_confirmed_at' => self::iso($a->agreement_confirmed_at),
            'reason' => $a->reason,
            'created_at' => self::iso($a->created_at),
            'clinic' => $a->relationLoaded('clinic') ? ['title' => $a->clinic->title, 'room_number' => $a->clinic->room_number] : null,
            'tenant' => $a->relationLoaded('tenant') ? ['name' => $a->tenant->name, 'phone' => $a->tenant->phone] : null,
        ];
    }

    /** @param iterable<mixed> $items */
    public static function page($paginator, callable $map): array
    {
        return [
            'data' => collect($paginator->items())->map($map)->values(),
            'meta' => ['page' => $paginator->currentPage(), 'per_page' => $paginator->perPage(), 'total' => $paginator->total()],
        ];
    }
}
