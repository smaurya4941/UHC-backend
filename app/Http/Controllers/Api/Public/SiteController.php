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
            ],
        ]);
    }
}
