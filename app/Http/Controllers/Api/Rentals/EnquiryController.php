<?php

namespace App\Http\Controllers\Api\Rentals;

use App\Enums\EnquiryStatus;
use App\Enums\VisitStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\RentalPresenter as P;
use App\Models\RentalEnquiry;
use App\Models\RentalVisit;
use App\Services\Rentals\ManageEnquiries;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Admin leads and visits (permission rentals.manage). Applicant contact data is staff-only (FR-ENQ-013).
 * Statuses change only through explicit transition actions.
 */
class EnquiryController extends Controller
{
    public function __construct(private ManageEnquiries $enquiries) {}

    private function detail(int $id): array
    {
        return P::enquiry(RentalEnquiry::with(['clinic', 'assignee', 'notes.actor', 'visits.clinic', 'visits.assignee', 'reservations', 'allocations'])->findOrFail($id), true);
    }

    /** GET /admin/enquiries?status=&q=&clinic_id=&follow_up=due&assigned_to=&from=&to=&page= */
    public function index(Request $r): JsonResponse
    {
        $r->validate(['status' => ['nullable', Rule::enum(EnquiryStatus::class)], 'q' => 'nullable|string|max:100', 'clinic_id' => 'nullable|integer',
            'follow_up' => 'nullable|in:due', 'assigned_to' => 'nullable|integer', 'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d', 'page' => 'integer|min:1', 'per_page' => 'integer|between:1,100']);
        $zone = config('uhc.business_timezone');
        $page = RentalEnquiry::with(['clinic', 'assignee'])
            ->when($r->query('status'), fn ($q, $s) => $q->where('status', $s))
            ->when($r->query('clinic_id'), fn ($q, $c) => $q->where('clinic_id', $c))
            ->when($r->query('assigned_to'), fn ($q, $u) => $q->where('assigned_to', $u))
            ->when($r->query('follow_up') === 'due', fn ($q) => $q->whereNotNull('next_follow_up_at')->where('next_follow_up_at', '<=', now())
                ->whereIn('status', [EnquiryStatus::New->value, EnquiryStatus::Contacted->value, EnquiryStatus::VisitScheduled->value, EnquiryStatus::UnderDiscussion->value]))
            ->when($r->query('from'), fn ($q, $d) => $q->where('created_at', '>=', \Carbon\CarbonImmutable::parse($d, $zone)->startOfDay()->utc()))
            ->when($r->query('to'), fn ($q, $d) => $q->where('created_at', '<', \Carbon\CarbonImmutable::parse($d, $zone)->addDay()->startOfDay()->utc()))
            ->when($r->query('q'), fn ($q, $t) => $q->where(fn ($q) => $q->where('name', 'like', '%'.$t.'%')->orWhere('reference', 'like', '%'.$t.'%')
                ->orWhere('phone', 'like', '%'.preg_replace('/\D+/', '', $t).'%')->orWhere('email', 'like', '%'.$t.'%')))
            ->orderByDesc('created_at')->orderByDesc('id')->paginate($r->integer('per_page', 20));

        return response()->json(P::page($page, fn ($e) => P::enquiry($e)));
    }

    public function show(RentalEnquiry $enquiry): JsonResponse
    {
        return response()->json(['data' => $this->detail($enquiry->id)]);
    }

    /** POST /admin/enquiries/{id}/transition {target, reason?} */
    public function transition(Request $r, RentalEnquiry $enquiry): JsonResponse
    {
        $in = $r->validate(['target' => ['required', Rule::enum(EnquiryStatus::class)], 'reason' => 'nullable|string|max:500']);
        $this->enquiries->transition($r->user(), $enquiry, $in['target'], $in['reason'] ?? null);

        return response()->json(['data' => $this->detail($enquiry->id)]);
    }

    public function note(Request $r, RentalEnquiry $enquiry): JsonResponse
    {
        $in = $r->validate(['note' => 'required|string|min:2|max:2000']);

        return response()->json(['data' => P::note($this->enquiries->addNote($r->user(), $enquiry, $in['note']))], 201);
    }

    /** PATCH /admin/enquiries/{id}/follow-up {next_follow_up_at?, assigned_to?} */
    public function followUp(Request $r, RentalEnquiry $enquiry): JsonResponse
    {
        $in = $r->validate(['next_follow_up_at' => 'sometimes|nullable|date', 'assigned_to' => 'sometimes|nullable|integer']);
        $this->enquiries->setFollowUp($r->user(), $enquiry, $in);

        return response()->json(['data' => $this->detail($enquiry->id)]);
    }

    // ------------------------------------------------------------------ visits

    public function scheduleVisit(Request $r, RentalEnquiry $enquiry): JsonResponse
    {
        $in = $r->validate(['scheduled_at' => 'required|date', 'assigned_to' => 'nullable|integer', 'notes' => 'nullable|string|max:1000', 'clinic_id' => 'nullable|integer|exists:clinics,id']);
        $visit = $this->enquiries->scheduleVisit($r->user(), $enquiry, $in);

        return response()->json(['data' => P::visit($visit->load(['clinic', 'assignee']))], 201);
    }

    /** GET /admin/visits?status=&from=&to= */
    public function visits(Request $r): JsonResponse
    {
        $r->validate(['status' => ['nullable', Rule::enum(VisitStatus::class)], 'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d', 'page' => 'integer|min:1', 'per_page' => 'integer|between:1,100']);
        $zone = config('uhc.business_timezone');
        $page = RentalVisit::with(['enquiry', 'clinic', 'assignee'])
            ->when($r->query('status'), fn ($q, $s) => $q->where('status', $s))
            ->when($r->query('from'), fn ($q, $d) => $q->where('scheduled_at', '>=', \Carbon\CarbonImmutable::parse($d, $zone)->startOfDay()->utc()))
            ->when($r->query('to'), fn ($q, $d) => $q->where('scheduled_at', '<', \Carbon\CarbonImmutable::parse($d, $zone)->addDay()->startOfDay()->utc()))
            ->orderByRaw('scheduled_at IS NULL')->orderBy('scheduled_at')->orderBy('id')->paginate($r->integer('per_page', 20));

        return response()->json(P::page($page, fn ($v) => P::visit($v)));
    }

    public function showVisit(RentalVisit $visit): JsonResponse
    {
        return response()->json(['data' => P::visit($visit->load(['enquiry', 'clinic', 'assignee']))]);
    }

    /** POST /admin/visits/{id}/transition {target: scheduled|cancelled|completed|no_show, scheduled_at?, reason?, notes?, assigned_to?} */
    public function transitionVisit(Request $r, RentalVisit $visit): JsonResponse
    {
        $in = $r->validate(['target' => ['required', Rule::enum(VisitStatus::class)], 'scheduled_at' => 'required_if:target,scheduled|nullable|date', 'reason' => 'required_if:target,cancelled|nullable|string|max:500',
            'notes' => 'sometimes|nullable|string|max:1000', 'assigned_to' => 'sometimes|nullable|integer']);
        $v = $this->enquiries->transitionVisit($r->user(), $visit, $in['target'], $in);

        return response()->json(['data' => P::visit($v->load(['enquiry', 'clinic', 'assignee']))]);
    }
}
