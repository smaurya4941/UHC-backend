<?php

namespace App\Services\Rentals;

use App\Enums\ClinicStatus;
use App\Exceptions\ApiException;
use App\Models\Appointment;
use App\Models\Building;
use App\Models\Clinic;
use App\Models\Facility;
use App\Models\Floor;
use App\Models\User;
use App\Support\Audit;
use App\Support\Transaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Admin inventory: buildings, floors, clinics, facilities, status, publication, pricing (FR-CLN-001…017).
 *
 * Operational status, publication and price are changed ONLY by their own actions, never through the
 * generic update. Nothing is hard-deleted. Every clinic write runs under ClinicLock, the same lock the
 * rental and appointment writers take, so a status change and a new commitment cannot both win.
 */
class ManageInventory
{
    public function __construct(private ClinicConflicts $conflicts, private RentalEvents $events) {}

    // ------------------------------------------------------------------ buildings and floors

    /** @param array{name: string, address: string} $in */
    public function createBuilding(User $actor, array $in): Building
    {
        return DB::transaction(function () use ($actor, $in) {
            $b = Building::create(['name' => $in['name'], 'address' => $in['address'], 'active' => true]);
            Audit::record('building.created', $b, null, ['name' => $b->name], null, $actor->id);

            return $b;
        });
    }

    /** @param array<string, mixed> $in name, address and/or active (+ reason when deactivating) */
    public function updateBuilding(User $actor, Building $building, array $in): Building
    {
        // Lock every clinic of the building (ascending ids, each through the room → clinic protocol) before deactivating.
        $deactivating = array_key_exists('active', $in) && ! $in['active'] && $building->active;
        if ($deactivating) {
            foreach (Clinic::where('building_id', $building->id)->orderBy('id')->pluck('id') as $clinicId) {
                ClinicLock::run($clinicId, function (Clinic $clinic) {
                    if ($open = $this->openCommitments($clinic)) {
                        throw new ApiException(409, 'CLINIC_HAS_COMMITMENTS', 'A clinic in this building still has rentals, holds or consultations. Resolve them first.', details: ['conflicts' => $open]);
                    }
                });
            }
        }

        return Transaction::run(function () use ($actor, $building, $in) {
            $b = Building::whereKey($building->id)->lockForUpdate()->firstOrFail();
            $before = $b->only(['name', 'active']);
            $b->fill(array_intersect_key($in, array_flip(['name', 'address'])));
            if (array_key_exists('active', $in)) {
                $b->active = (bool) $in['active'];
            }
            $b->save();
            Audit::record($before['active'] !== $b->active ? ($b->active ? 'building.activated' : 'building.deactivated') : 'building.updated',
                $b, $before, $b->only(['name', 'active']), $in['reason'] ?? null, $actor->id);

            return $b;
        });
    }

    /** @param array{building_id: int|string, number: int, label: string} $in */
    public function createFloor(User $actor, array $in): Floor
    {
        return DB::transaction(function () use ($actor, $in) {
            $f = Floor::create(['building_id' => $in['building_id'], 'number' => $in['number'], 'label' => $in['label']]);
            Audit::record('floor.created', $f, null, $f->only(['building_id', 'number', 'label']), null, $actor->id);

            return $f;
        });
    }

    /** @param array{number?: int, label?: string} $in */
    public function updateFloor(User $actor, Floor $floor, array $in): Floor
    {
        return DB::transaction(function () use ($actor, $floor, $in) {
            $f = Floor::whereKey($floor->id)->lockForUpdate()->firstOrFail();
            $before = $f->only(['number', 'label']);
            $f->fill(array_intersect_key($in, $before))->save();
            Audit::record('floor.updated', $f, $before, $f->only(['number', 'label']), null, $actor->id);

            return $f;
        });
    }

    // ------------------------------------------------------------------ facilities

    /** @param array{name: string, icon?: string|null, active?: bool} $in */
    public function saveFacility(User $actor, ?Facility $facility, array $in): Facility
    {
        return DB::transaction(function () use ($actor, $facility, $in) {
            $f = $facility ? Facility::whereKey($facility->id)->lockForUpdate()->firstOrFail() : new Facility(['active' => true]);
            $before = $f->exists ? $f->only(['name', 'icon', 'active']) : null;
            $f->fill(array_intersect_key($in, array_flip(['name', 'icon', 'active'])))->save();
            Audit::record($before ? 'facility.updated' : 'facility.created', $f, $before, $f->only(['name', 'icon', 'active']), null, $actor->id);

            return $f;
        });
    }

    // ------------------------------------------------------------------ clinics

    /** @param array<string, mixed> $in validated CreateClinicRequest data */
    public function createClinic(User $actor, array $in): Clinic
    {
        $floor = Floor::findOrFail($in['floor_id']);

        return DB::transaction(function () use ($actor, $in, $floor) {
            $clinic = Clinic::create([
                'building_id' => $floor->building_id, 'floor_id' => $floor->id,
                'room_number' => $in['room_number'], 'slug' => $this->slugFor($in['title'], $in['room_number']),
                'title' => $in['title'], 'area_sqft' => $in['area_sqft'], 'description' => $in['description'] ?? null,
                'furnishing' => $in['furnishing'] ?? null, 'available_from' => $in['available_from'] ?? null,
                'internal_notes' => $in['internal_notes'] ?? null,
                'consultation_room_id' => $in['consultation_room_id'] ?? null,
                // Never public by default (FR-CLN-016): publication is its own, guarded action.
                'operational_status' => ClinicStatus::Active, 'published' => false, 'show_price' => false,
            ]);
            Audit::record('clinic.created', $clinic, null, ['room_number' => $clinic->room_number, 'building_id' => $clinic->building_id], null, $actor->id);

            return $clinic;
        });
    }

    /**
     * Edit descriptive fields. Location (floor, room number, linked consultation room) cannot move while
     * the clinic has commitments. `version` must match, so an edit from a stale screen is rejected.
     *
     * @param  array<string, mixed>  $in
     */
    public function updateClinic(User $actor, Clinic $clinic, array $in): Clinic
    {
        return ClinicLock::run($clinic->id, function (Clinic $c) use ($actor, $in) {
            $this->assertVersion($c, (int) $in['version']);
            $before = $c->only(['title', 'room_number', 'floor_id', 'area_sqft', 'furnishing', 'available_from', 'consultation_room_id']);

            $moving = (isset($in['floor_id']) && (int) $in['floor_id'] !== $c->floor_id)
                || (isset($in['room_number']) && $in['room_number'] !== $c->room_number)
                || (array_key_exists('consultation_room_id', $in) && $in['consultation_room_id'] !== $c->consultation_room_id);
            if ($moving && $open = $this->openCommitments($c)) {
                throw new ApiException(409, 'CLINIC_HAS_COMMITMENTS', 'This clinic has rentals, holds or consultations, so its location cannot change.', details: ['conflicts' => $open]);
            }
            if (isset($in['floor_id']) && (int) $in['floor_id'] !== $c->floor_id) {
                $floor = Floor::findOrFail($in['floor_id']);
                $c->floor_id = $floor->id;
                $c->building_id = $floor->building_id;
            }
            foreach (['room_number', 'title', 'area_sqft', 'description', 'furnishing', 'available_from', 'internal_notes', 'consultation_room_id'] as $field) {
                if (array_key_exists($field, $in)) {
                    $c->{$field} = $in[$field];
                }
            }
            if ($c->published) {
                $this->assertPublishable($c, false);
            }
            $c->version++;
            $c->save();
            Audit::record('clinic.updated', $c, $before, $c->only(array_keys($before)), null, $actor->id);

            return $c;
        });
    }

    /**
     * Operational state change (Phase 2 §6.7.1). Going to maintenance or inactive over existing commitments is
     * refused, except emergency maintenance, which is flagged: nobody is cancelled and the commitments are returned.
     *
     * @return array{clinic: Clinic, conflicts: list<array<string, mixed>>}
     */
    public function setStatus(User $actor, Clinic $clinic, string $target, string $reason, bool $emergency = false): array
    {
        $to = ClinicStatus::from($target);

        return ClinicLock::run($clinic->id, function (Clinic $c) use ($actor, $to, $reason, $emergency) {
            if ($c->operational_status === $to) {
                throw new ApiException(409, 'INVALID_STATUS_TRANSITION', 'The clinic is already in that state.');
            }
            $open = $to === ClinicStatus::Active ? [] : $this->openCommitments($c);
            if ($to === ClinicStatus::Inactive && $open) {
                throw new ApiException(409, 'CLINIC_HAS_COMMITMENTS', 'Resolve the rentals, holds and consultations first, then deactivate.', details: ['conflicts' => $open]);
            }
            if ($to === ClinicStatus::Maintenance && $open && ! $emergency) {
                throw new ApiException(409, 'CLINIC_HAS_COMMITMENTS', 'The clinic has commitments. Confirm emergency maintenance to proceed; nothing is cancelled automatically.', details: ['conflicts' => $open]);
            }
            if ($to === ClinicStatus::Active && ! $c->building->active) {
                throw new ApiException(409, 'INVALID_STATUS_TRANSITION', 'Activate the building first.');
            }
            $from = $c->operational_status;
            $c->operational_status = $to;
            $c->version++;
            $c->save();
            $flagged = $to === ClinicStatus::Maintenance && $open !== [];
            Audit::record($flagged ? 'clinic.emergency_maintenance' : 'clinic.status_changed', $c, ['operational_status' => $from->value],
                ['operational_status' => $to->value, 'conflicts' => count($open)], $reason, $actor->id);
            if ($flagged) {
                $this->events->notifyStaff('rental.emergency_maintenance', 'clinic:'.$c->id, $actor->id);
            }

            return ['clinic' => $c, 'conflicts' => $flagged ? $open : []];
        });
    }

    public function publish(User $actor, Clinic $clinic): Clinic
    {
        return ClinicLock::run($clinic->id, function (Clinic $c) use ($actor) {
            $this->assertPublishable($c, true);
            $c->published = true;
            $c->version++;
            $c->save();
            Audit::record('clinic.published', $c, ['published' => false], ['published' => true], null, $actor->id);

            return $c;
        });
    }

    public function unpublish(User $actor, Clinic $clinic, string $reason): Clinic
    {
        return ClinicLock::run($clinic->id, function (Clinic $c) use ($actor, $reason) {
            $c->published = false;
            $c->version++;
            $c->save();
            Audit::record('clinic.unpublished', $c, ['published' => true], ['published' => false], $reason, $actor->id);

            return $c;
        });
    }

    /** @param list<int|string> $ids */
    public function syncFacilities(User $actor, Clinic $clinic, array $ids): Clinic
    {
        return ClinicLock::run($clinic->id, function (Clinic $c) use ($actor, $ids) {
            $ids = array_map('intval', array_values(array_unique($ids)));
            $current = $c->facilities()->pluck('facilities.id')->all();
            // An inactive facility cannot be newly assigned (it may stay on clinics that already have it).
            $inactive = Facility::whereIn('id', array_diff($ids, $current))->where('active', false)->exists();
            if ($inactive || Facility::whereIn('id', $ids)->count() !== count($ids)) {
                throw ValidationException::withMessages(['facility_ids' => 'Choose active facilities from the list.']);
            }
            $c->facilities()->sync($ids);
            $c->version++;
            $c->save();
            Audit::record('clinic.facilities_changed', $c, ['facility_ids' => $current], ['facility_ids' => $ids], null, $actor->id);

            return $c;
        });
    }

    /** @param list<int|string> $ids */
    public function syncSpecializations(User $actor, Clinic $clinic, array $ids): Clinic
    {
        return ClinicLock::run($clinic->id, function (Clinic $c) use ($actor, $ids) {
            $ids = array_map('intval', array_values(array_unique($ids)));
            $current = $c->specializations()->pluck('specializations.id')->all();
            $c->specializations()->sync($ids);
            $c->version++;
            $c->save();
            Audit::record('clinic.specialties_changed', $c, ['ids' => $current], ['ids' => $ids], null, $actor->id);

            return $c;
        });
    }

    /**
     * Catalogue price. Existing allocations keep their agreed terms: they are snapshots (FR-ALL-011).
     *
     * @param  array{rent_minor: int|null, deposit_minor: int|null, show_price: bool, reason: string}  $in
     */
    public function setPricing(User $actor, Clinic $clinic, array $in): Clinic
    {
        return ClinicLock::run($clinic->id, function (Clinic $c) use ($actor, $in) {
            if ($in['show_price'] && ($in['rent_minor'] ?? null) === null) {
                throw ValidationException::withMessages(['rent_minor' => 'Set a rent before showing the price publicly.']);
            }
            $before = $c->only(['rent_minor', 'deposit_minor', 'show_price']);
            $c->rent_minor = $in['rent_minor'];
            $c->deposit_minor = $in['deposit_minor'] ?? null;
            $c->show_price = $in['show_price'];
            $c->version++;
            $c->save();
            Audit::record('clinic.pricing_changed', $c, $before, $c->only(array_keys($before)), $in['reason'], $actor->id);

            return $c;
        });
    }

    // ------------------------------------------------------------------ helpers

    /**
     * Publication needs a title, description, area, floor and at least one photo (FR-CLN-016).
     * Used on publish and again while a published clinic is edited, so it can never silently become incomplete.
     */
    public function assertPublishable(Clinic $c, bool $needsActive): void
    {
        $missing = [];
        foreach (['title', 'description', 'area_sqft', 'floor_id'] as $field) {
            if (blank($c->{$field})) {
                $missing[$field] = ['This is required before the clinic can be published.'];
            }
        }
        if (! $c->images()->exists()) {
            $missing['images'] = ['Add at least one photo before publishing.'];
        }
        if ($needsActive && $c->operational_status !== ClinicStatus::Active) {
            $missing['operational_status'] = ['Only an active clinic can be published.'];
        }
        if ($missing) {
            throw new ApiException(422, 'CLINIC_INCOMPLETE', 'The clinic is not ready to be published.', $missing);
        }
    }

    /**
     * What still depends on this clinic: tenancies not yet over, live holds, upcoming maintenance and
     * upcoming consultations in its linked room. Pass to the caller as `conflicts` details.
     *
     * @return list<array<string, mixed>>
     */
    public function openCommitments(Clinic $clinic): array
    {
        $today = ClinicConflicts::today();
        $out = $this->conflicts->commitments($clinic->id, $today, '9999-12-31')
            ->reject(fn ($c) => $c['type'] === 'block')   // maintenance is not a commitment to anyone
            ->map(fn ($c) => ['type' => $c['type'], 'starts_on' => $c['starts_on'], 'ends_on' => $c['ends_on']])->all();
        if ($clinic->consultation_room_id) {
            $appointments = Appointment::holding()->where('mode', 'in_clinic')->where('consultation_room_id', $clinic->consultation_room_id)
                ->where('ends_at', '>', now())->orderBy('starts_at')->get(['reference', 'starts_at']);
            foreach ($appointments as $a) {
                $out[] = ['type' => 'appointment', 'reference' => $a->reference, 'starts_at' => $a->starts_at->toIso8601String()];
            }
        }

        return $out;
    }

    public function assertVersion(Clinic $c, int $expected): void
    {
        if ($c->version !== $expected) {
            throw new ApiException(409, 'STALE_RECORD', 'This clinic was changed by someone else. Reload and try again.', details: ['version' => $c->version]);
        }
    }

    private function slugFor(string $title, string $room): string
    {
        $base = Str::slug($title.' '.$room) ?: 'clinic-'.Str::slug($room);
        $slug = $base;
        for ($i = 2; Clinic::where('slug', $slug)->exists(); $i++) {
            $slug = $base.'-'.$i;
        }

        return $slug;
    }
}
