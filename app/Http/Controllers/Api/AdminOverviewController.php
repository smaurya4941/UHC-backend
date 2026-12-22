<?php

namespace App\Http\Controllers\Api;

use App\Enums\AppointmentStatus;
use App\Enums\EnquiryStatus;
use App\Enums\RescheduleStatus;
use App\Enums\VerificationStatus;
use App\Http\Controllers\Controller;
use App\Models\Appointment;
use App\Enums\ContactMessageStatus;
use App\Enums\PaymentEventType;
use App\Enums\PaymentMethod;
use App\Models\PaymentEvent;
use App\Models\PaymentOrder;
use App\Models\ClinicAllocation;
use App\Models\ContactMessage;
use App\Models\ClinicReservation;
use App\Models\DoctorProfile;
use App\Models\RentalEnquiry;
use App\Models\RescheduleRequest;
use App\Models\Testimonial;
use App\Models\UserRole;
use App\Services\Rentals\ClinicConflicts;
use Illuminate\Http\JsonResponse;

/** GET /admin/overview: counts that tell an admin what needs attention today (permission doctors.manage). */
class AdminOverviewController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $tz = config('uhc.business_timezone');
        $dayStart = now($tz)->startOfDay()->utc();
        $dayEnd = now($tz)->addDay()->startOfDay()->utc();
        $today = ClinicConflicts::today();
        $soon = now($tz)->addDays(30)->toDateString();

        $byStatus = Appointment::query()->where('starts_at', '>=', $dayStart)->where('starts_at', '<', $dayEnd)
            ->selectRaw('status, COUNT(*) AS n')->groupBy('status')->pluck('n', 'status');

        return response()->json(['data' => [
            'generated_at' => now()->toIso8601String(),
            'consult' => [
                'today_total' => (int) $byStatus->sum(),
                'today_by_status' => collect(AppointmentStatus::cases())->mapWithKeys(fn ($s) => [$s->value => (int) ($byStatus[$s->value] ?? 0)]),
                // Requests never expire (22 Dec 2026): every one still waiting for the doctor counts.
                'pending_confirmation' => Appointment::where('status', AppointmentStatus::PendingConfirmation->value)->count(),
                'reschedule_requests_open' => RescheduleRequest::where('status', RescheduleStatus::Pending->value)->count(),
                'doctors_published' => DoctorProfile::visible()->count(),
                // Simplified onboarding: "awaiting review" means doctors the admin has not published yet.
                'doctors_awaiting_review' => config('uhc.doctor_verification')
                    ? DoctorProfile::where('verification_status', VerificationStatus::PendingReview->value)->count()
                    : DoctorProfile::whereNull('published_at')->whereHas('user', fn ($u) => $u->where('status', 'active'))->count(),
            ],
            // Simplified rental process: only the enquiry count. Hold/tenancy/follow-up counts are added by fullRentalCounts().
            'rentals' => [
                'new_enquiries' => RentalEnquiry::where('status', EnquiryStatus::New->value)->count(),
                ...(config('uhc.rentals_full') ? $this->fullRentalCounts($today, $soon) : []),
            ],
            'people' => [
                'patients' => UserRole::where('role', 'patient')->count(),
                'staff' => UserRole::whereIn('role', ['admin', 'receptionist'])->distinct()->count('user_id'),
            ],
            // Prepaid booking (22 Dec 2026): online money in today and anything to refund by hand.
            'payments' => [
                'today_received_minor' => (int) PaymentEvent::where('type', PaymentEventType::Received->value)->where('created_at', '>=', $dayStart)->where('created_at', '<', $dayEnd)->sum('amount_minor'),
                'today_online_count' => PaymentEvent::where('type', PaymentEventType::Received->value)->where('method', PaymentMethod::Razorpay->value)->where('created_at', '>=', $dayStart)->where('created_at', '<', $dayEnd)->count(),
                'needs_attention' => PaymentEvent::where('type', PaymentEventType::Received->value)
                    ->whereNotExists(fn ($q) => $q->from('payment_events as later')->whereColumn('later.prior_event_id', 'payment_events.id'))
                    ->whereIn('appointment_id', Appointment::whereIn('status', [AppointmentStatus::Cancelled->value, AppointmentStatus::Rejected->value, AppointmentStatus::Expired->value])->select('id'))
                    ->count() + PaymentOrder::where('duplicate', true)->count(),
            ],
            'contact' => ['new_messages' => ContactMessage::where('status', ContactMessageStatus::New->value)->count()],
            'content' => ['testimonials_published' => Testimonial::where('is_published', true)->count()],
        ]]);
    }

    /** Archived with the full rental workflow (UHC_RENTALS_FULL=true). @return array<string, int> */
    private function fullRentalCounts(string $today, string $soon): array
    {
        return [
            'follow_ups_due' => RentalEnquiry::whereIn('status', collect(EnquiryStatus::cases())->filter->isOpen()->map->value->all())->where('next_follow_up_at', '<=', now())->count(),
            'active_holds' => ClinicReservation::effective()->count(),
            'tenancies_ending_30_days' => ClinicAllocation::occupying()->where('starts_on', '<=', $today)
                ->whereRaw('COALESCE(effective_end, ends_on) > ?', [$today])->whereRaw('COALESCE(effective_end, ends_on) <= ?', [$soon])->count(),
        ];
    }
}
