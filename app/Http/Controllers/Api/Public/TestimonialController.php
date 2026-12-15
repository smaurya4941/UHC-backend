<?php

namespace App\Http\Controllers\Api\Public;

use App\Http\Controllers\Controller;
use App\Models\Testimonial;
use Illuminate\Http\JsonResponse;

class TestimonialController extends Controller
{
    /** GET /api/v1/testimonials: published quotes only, in the order admins set. */
    public function index(): JsonResponse
    {
        $items = Testimonial::where('is_published', true)->orderBy('sort_order')->orderBy('id')->limit(12)->get();

        return response()->json(['data' => $items->map->toPublic()->values()]);
    }
}
