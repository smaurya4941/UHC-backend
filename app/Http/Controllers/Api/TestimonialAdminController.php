<?php

namespace App\Http\Controllers\Api;

use App\Enums\TestimonialRole;
use App\Http\Controllers\Controller;
use App\Models\Testimonial;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Admin management of testimonials (permission settings.manage). Every change is audited. */
class TestimonialAdminController extends Controller
{
    public function index(): JsonResponse
    {
        $items = Testimonial::orderBy('sort_order')->orderBy('id')->get();

        return response()->json(['data' => $items->map->toAdmin()->values()]);
    }

    public function store(Request $r): JsonResponse
    {
        $in = $r->validate($this->rules(true));

        $t = DB::transaction(function () use ($in) {
            $t = Testimonial::create($in)->fresh();
            Audit::record('testimonial.created', $t, null, ['is_published' => $t->is_published, 'author_role' => $t->author_role->value]);

            return $t;
        });

        return response()->json(['data' => $t->toAdmin()], 201);
    }

    public function update(Request $r, Testimonial $testimonial): JsonResponse
    {
        $in = $r->validate($this->rules(false));

        DB::transaction(function () use ($in, $testimonial) {
            $before = ['is_published' => $testimonial->is_published, 'sort_order' => $testimonial->sort_order];
            $testimonial->update($in);
            Audit::record('testimonial.updated', $testimonial, $before, ['is_published' => $testimonial->is_published, 'sort_order' => $testimonial->sort_order]);
        });

        return response()->json(['data' => $testimonial->fresh()->toAdmin()]);
    }

    public function destroy(Testimonial $testimonial): JsonResponse
    {
        DB::transaction(function () use ($testimonial) {
            Audit::record('testimonial.deleted', $testimonial, ['is_published' => $testimonial->is_published]);
            $testimonial->delete();
        });

        return response()->json(null, 204);
    }

    /** @return array<string, mixed> */
    private function rules(bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return [
            'author_name' => [$req, 'string', 'min:2', 'max:100'],
            'author_role' => [$req, Rule::in(TestimonialRole::values())],
            'author_title' => ['sometimes', 'nullable', 'string', 'max:120'],
            'quote' => [$req, 'string', 'min:10', 'max:400'],
            'is_published' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'between:0,65000'],
        ];
    }
}
