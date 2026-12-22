<?php

namespace App\Http\Controllers\Api\Public;

use App\Http\Controllers\Controller;
use App\Support\Settings;
use Illuminate\Http\JsonResponse;

class SiteController extends Controller
{
    /** GET /api/v1/site-info: public contact details used by header/footer. */
    public function __invoke(): JsonResponse
    {
        return response()->json([
            'data' => [
                'name' => 'Unified Health Clinics',
                'short_name' => 'UHC',
                'tagline' => 'Complete Care. Connected.',
                'contact_phone' => Settings::get('site.contact_phone'),
                'contact_email' => Settings::get('site.contact_email'),
                'address' => Settings::get('site.address'),
                'timezone' => config('uhc.business_timezone'),
                // Version of the contact-consent text the public rental enquiry form must send back.
                'rental' => ['consent_version' => Settings::get('legal.rental_contact_consent_version')],
                // Policies the booking screens quote to patients; never hardcoded in the UI.
                'booking' => [
                    'terms_version' => Settings::get('legal.booking_terms_version'),
                    'cancel_cutoff_hours' => Settings::get('booking.cancel_cutoff_hours'),
                    // Prepaid booking: patients pay online before the request reaches the doctor.
                    'prepaid' => (bool) config('uhc.prepaid_booking'),
                    'payment_hold_minutes' => Settings::get('payment.hold_minutes'),
                    'advance_days' => Settings::get('booking.advance_days'),
                    'max_reschedules' => Settings::get('booking.max_reschedules'),
                ],
            ],
        ]);
    }
}
