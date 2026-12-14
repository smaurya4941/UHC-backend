<?php

namespace App\Http\Controllers\Api\Rentals;

use App\Enums\ClinicStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Rentals\ClinicRequest;
use App\Http\Resources\RentalPresenter as P;
use App\Models\Building;
use App\Models\Clinic;
use App\Models\ClinicBlock;
use App\Models\Facility;
use App\Models\Floor;
use App\Services\Rentals\ClinicAvailability;
use App\Services\Rentals\ClinicConflicts;
use App\Services\Rentals\ManageBlocks;
use App\Services\Rentals\ManageInventory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Admin inventory (permission inventory.manage): buildings, floors, facilities, clinics, status, publication,
 * pricing and maintenance blocks. Thin: rules live in ManageInventory / ManageBlocks. No endpoint hard-deletes.
 */
class InventoryController extends Controller
{
    public function __construct(private ManageInventory $inventory, private ClinicAvailability $availability) {}

    private function clinicQuery()
    {
        return Clinic::with(['building', 'floor', 'facilities', 'specializations', 'images']);
    }

    private function clinicOut(Clinic $c, int $status = 200): JsonResponse
    {
        $c = $this->clinicQuery()->findOrFail($c->id);

        return response()->json(['data' => P::clinicAdmin($c, $this->availability->displayFor(collect([$c]))[$c->id])], $status);
    }

    // ------------------------------------------------------------------ buildings / floors / facilities

    public function buildings(): JsonResponse
    {
        return response()->json(['data' => Building::orderBy('name')->get()->map(P::building(...))]);
    }

    public function storeBuilding(Request $r): JsonResponse
    {
        $in = $r->validate(['name' => 'required|string|min:2|max:150|unique:buildings,name', 'address' => 'required|string|min:5|max:1000']);

        return response()->json(['data' => P::building($this->inventory->createBuilding($r->user(), $in))], 201);
    }

    public function updateBuilding(Request $r, Building $building): JsonResponse
    {
        $in = $r->validate([
            'name' => ['sometimes', 'string', 'min:2', 'max:150', Rule::unique('buildings', 'name')->ignore($building->id)],
            'address' => 'sometimes|string|min:5|max:1000', 'active' => 'sometimes|boolean', 'reason' => 'required_with:active|nullable|string|max:500',
        ]);

        return response()->json(['data' => P::building($this->inventory->updateBuilding($r->user(), $building, $in))]);
    }

    public function floors(Request $r): JsonResponse
    {
        $r->validate(['building_id' => 'nullable|integer']);

        return response()->json(['data' => Floor::when($r->query('building_id'), fn ($q, $b) => $q->where('building_id', $b))
            ->orderBy('building_id')->orderBy('number')->get()->map(P::floor(...))]);
    }

    public function storeFloor(Request $r): JsonResponse
    {
        $in = $r->validate([
            'building_id' => 'required|integer|exists:buildings,id',
            'number' => ['required', 'integer', 'between:-5,200', Rule::unique('floors', 'number')->where('building_id', $r->input('building_id'))],
            'label' => 'required|string|min:1|max:80',
        ]);

        return response()->json(['data' => P::floor($this->inventory->createFloor($r->user(), $in))], 201);
    }

    public function updateFloor(Request $r, Floor $floor): JsonResponse
    {
        $in = $r->validate([
            'number' => ['sometimes', 'integer', 'between:-5,200', Rule::unique('floors', 'number')->where('building_id', $floor->building_id)->ignore($floor->id)],
            'label' => 'sometimes|string|min:1|max:80',
        ]);

        return response()->json(['data' => P::floor($this->inventory->updateFloor($r->user(), $floor, $in))]);
    }

    public function facilities(): JsonResponse
    {
        return response()->json(['data' => Facility::orderBy('name')->get()->map(P::facility(...))]);
    }

    public function storeFacility(Request $r): JsonResponse
    {
        $in = $r->validate(['name' => 'required|string|min:2|max:100|unique:facilities,name', 'icon' => 'nullable|string|max:40|alpha_dash']);

        return response()->json(['data' => P::facility($this->inventory->saveFacility($r->user(), null, $in))], 201);
    }

    public function updateFacility(Request $r, Facility $facility): JsonResponse
    {
        $in = $r->validate([
            'name' => ['sometimes', 'string', 'min:2', 'max:100', Rule::unique('facilities', 'name')->ignore($facility->id)],
            'icon' => 'sometimes|nullable|string|max:40|alpha_dash', 'active' => 'sometimes|boolean',
        ]);

        return response()->json(['data' => P::facility($this->inventory->saveFacility($r->user(), $facility, $in))]);
    }

    // ------------------------------------------------------------------ clinics

    /** GET /admin/clinics?q=&building_id=&floor_id=&status=&published=&page= */
    public function clinics(Request $r): JsonResponse
    {
        $r->validate(['q' => 'nullable|string|max:100', 'building_id' => 'nullable|integer', 'floor_id' => 'nullable|integer',
            'status' => ['nullable', Rule::enum(ClinicStatus::class)], 'published' => 'nullable|boolean', 'page' => 'integer|min:1', 'per_page' => 'integer|between:1,100']);
        $page = $this->clinicQuery()
            ->when($r->query('q'), fn ($q, $t) => $q->where(fn ($q) => $q->where('title', 'like', '%'.$t.'%')->orWhere('room_number', 'like', '%'.$t.'%')))
            ->when($r->query('building_id'), fn ($q, $v) => $q->where('building_id', $v))
            ->when($r->query('floor_id'), fn ($q, $v) => $q->where('floor_id', $v))
            ->when($r->query('status'), fn ($q, $v) => $q->where('operational_status', $v))
            ->when($r->query('published') !== null, fn ($q) => $q->where('published', $r->boolean('published')))
            ->orderBy('building_id')->orderBy('floor_id')->orderBy('room_number')->orderBy('id')->paginate($r->integer('per_page', 20));
        $display = $this->availability->displayFor(collect($page->items()));

        return response()->json(P::page($page, fn (Clinic $c) => P::clinicAdmin($c, $display[$c->id])));
    }

    public function showClinic(Clinic $clinic): JsonResponse
    {
        return $this->clinicOut($clinic);
    }

    public function storeClinic(ClinicRequest $r): JsonResponse
    {
        return $this->clinicOut($this->inventory->createClinic($r->user(), $r->validated()), 201);
    }

    public function updateClinic(ClinicRequest $r, Clinic $clinic): JsonResponse
    {
        return $this->clinicOut($this->inventory->updateClinic($r->user(), $clinic, $r->validated()));
    }

    /** POST /admin/clinics/{id}/status {target, reason, emergency?} */
    public function status(Request $r, Clinic $clinic): JsonResponse
    {
        $in = $r->validate(['target' => ['required', Rule::enum(ClinicStatus::class)], 'reason' => 'required|string|min:3|max:500', 'emergency' => 'sometimes|boolean']);
        $result = $this->inventory->setStatus($r->user(), $clinic, $in['target'], $in['reason'], (bool) ($in['emergency'] ?? false));
        $c = $this->clinicQuery()->findOrFail($result['clinic']->id);

        return response()->json(['data' => P::clinicAdmin($c, $this->availability->displayFor(collect([$c]))[$c->id]), 'meta' => ['conflicts' => $result['conflicts']]]);
    }

    public function publish(Request $r, Clinic $clinic): JsonResponse
    {
        return $this->clinicOut($this->inventory->publish($r->user(), $clinic));
    }

    public function unpublish(Request $r, Clinic $clinic): JsonResponse
    {
        $in = $r->validate(['reason' => 'required|string|min:3|max:500']);

        return $this->clinicOut($this->inventory->unpublish($r->user(), $clinic, $in['reason']));
    }

    public function syncFacilities(Request $r, Clinic $clinic): JsonResponse
    {
        $in = $r->validate(['facility_ids' => 'present|array|max:50', 'facility_ids.*' => 'integer|distinct']);

        return $this->clinicOut($this->inventory->syncFacilities($r->user(), $clinic, $in['facility_ids']));
    }

    public function syncSpecialties(Request $r, Clinic $clinic): JsonResponse
    {
        $in = $r->validate(['specialization_ids' => 'present|array|max:50', 'specialization_ids.*' => 'integer|distinct|exists:specializations,id']);

        return $this->clinicOut($this->inventory->syncSpecializations($r->user(), $clinic, $in['specialization_ids']));
    }

    public function pricing(Request $r, Clinic $clinic): JsonResponse
    {
        $in = $r->validate([
            'rent_minor' => 'present|nullable|integer|min:0|max:100000000000', 'deposit_minor' => 'nullable|integer|min:0|max:100000000000',
            'show_price' => 'required|boolean', 'reason' => 'required|string|min:3|max:500',
        ]);

        return $this->clinicOut($this->inventory->setPricing($r->user(), $clinic, $in));
    }

    // ------------------------------------------------------------------ maintenance blocks and occupancy

    public function blocks(Clinic $clinic): JsonResponse
    {
        return response()->json(['data' => ClinicBlock::where('clinic_id', $clinic->id)->orderByDesc('starts_on')->orderByDesc('id')->get()->map(P::block(...))]);
    }

    /** POST /admin/clinics/{id}/blocks {starts_on, ends_on (exclusive), reason, emergency?} */
    public function storeBlock(Request $r, Clinic $clinic, ManageBlocks $blocks): JsonResponse
    {
        $in = $r->validate(['starts_on' => 'required|date_format:Y-m-d', 'ends_on' => 'required|date_format:Y-m-d|after:starts_on', 'reason' => 'required|string|min:3|max:255', 'emergency' => 'sometimes|boolean']);
        $result = $blocks->create($r->user(), $clinic->id, $in);

        return response()->json(['data' => P::block($result['block']), 'meta' => ['conflicts' => $result['conflicts']]], 201);
    }

    public function releaseBlock(Request $r, ClinicBlock $block, ManageBlocks $blocks): JsonResponse
    {
        $in = $r->validate(['reason' => 'required|string|min:3|max:500']);

        return response()->json(['data' => P::block($blocks->release($r->user(), $block, $in['reason']))]);
    }

    /** GET /admin/clinics/occupancy?date= : derived counts and rate (definition in the response). */
    public function occupancy(Request $r): JsonResponse
    {
        $r->validate(['date' => 'nullable|date_format:Y-m-d']);

        return response()->json(['data' => $this->availability->occupancy($r->query('date'))]);
    }

    /** GET /admin/clinics/{id}/availability?from=&to= : advisory; the write endpoints re-check under lock. */
    public function availability(Request $r, Clinic $clinic, ClinicConflicts $conflicts): JsonResponse
    {
        $in = $r->validate(['from' => 'required|date_format:Y-m-d', 'to' => 'required|date_format:Y-m-d|after:from']);
        $clinic->loadMissing('building');

        return response()->json(['data' => ['from' => $in['from'], 'to' => $in['to'], 'conflicts' => $conflicts->conflicts($clinic, $in['from'], $in['to'])]]);
    }
}
