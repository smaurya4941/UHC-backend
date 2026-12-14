<?php

namespace App\Http\Controllers\Api\Rentals;

use App\Http\Controllers\Api\Public\PublicClinicController;
use App\Http\Controllers\Controller;
use App\Http\Resources\RentalPresenter as P;
use App\Models\Clinic;
use App\Models\ClinicImage;
use App\Services\Rentals\ManageClinicImages;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Clinic photos (inventory.manage). Validation and re-encoding live in ManageClinicImages. */
class ClinicImageController extends Controller
{
    public function __construct(private ManageClinicImages $images) {}

    public function store(Request $r, Clinic $clinic): JsonResponse
    {
        $in = $r->validate(['image' => 'required|file', 'alt_text' => 'required|string|min:3|max:180', 'sort_order' => 'nullable|integer|min:0|max:1000']);

        return response()->json(['data' => P::image($this->images->add($r->user(), $clinic, $r->file('image'), $in['alt_text'], $in['sort_order'] ?? null))], 201);
    }

    public function update(Request $r, ClinicImage $image): JsonResponse
    {
        $in = $r->validate(['alt_text' => 'sometimes|string|min:3|max:180', 'sort_order' => 'sometimes|integer|min:0|max:1000']);

        return response()->json(['data' => P::image($this->images->update($r->user(), $image, $in))]);
    }

    public function destroy(Request $r, ClinicImage $image): JsonResponse
    {
        $this->images->delete($r->user(), $image);

        return response()->json(null, 204);
    }

    /** GET /admin/clinic-images/{id}/file : preview, including photos of unpublished clinics. Never cached publicly. */
    public function file(ClinicImage $image): StreamedResponse
    {
        return app(PublicClinicController::class)->stream($image, 'private, no-store');
    }
}
