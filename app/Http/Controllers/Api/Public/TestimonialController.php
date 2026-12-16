<?php

namespace App\Http\Controllers\Api\Public;

use App\Enums\TestimonialRole;
use App\Http\Controllers\Controller;
use App\Models\Testimonial;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TestimonialController extends Controller
{
    /** GET /api/v1/testimonials: published quotes only, in the order admins set. */
    public function index(Request $request): JsonResponse
    {
        $role = $request->validate(['role' => ['sometimes', 'required', Rule::enum(TestimonialRole::class)]])['role'] ?? null;
        $items = Testimonial::where('is_published', true)
            ->when($role, fn ($query, $role) => $query->where('author_role', $role))
            ->orderBy('sort_order')->orderBy('id')->limit(12)->get();

        return response()->json(['data' => $items->map->toPublic()->values()]);
    }
}
