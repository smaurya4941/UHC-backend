<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\Appointments\AssistedPatientRequest;
use App\Models\PatientProfile;
use App\Services\Appointments\CreateAssistedPatient;
use App\Support\Mask;
use App\Support\Phone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Reception patient lookup and assisted records (FR-REC-001/002, UI-REC-005).
 * Operational data only: contact details are masked in the list, no clinical content.
 */
class PatientController
{
    /** GET /patients?q= : name (3+ chars), phone, email or record id. */
    public function index(Request $r): JsonResponse
    {
        $r->validate(['q' => 'required|string|min:3|max:150', 'page' => 'integer|min:1', 'per_page' => 'integer|between:1,50']);
        $term = trim($r->query('q'));
        $email = mb_strtolower($term);
        $phone = Phone::normalize($term);
        // Phones are stored as +91XXXXXXXXXX, so match on the trailing digits.
        $digits = is_string($phone) && preg_match(Phone::PATTERN, $phone) ? substr($phone, 3) : preg_replace('/\D+/', '', $term);
        $q = PatientProfile::with('user')->where(function ($q) use ($term, $email, $digits) {
            $like = '%'.$term.'%';
            $byPhone = strlen($digits) >= 4;
            $q->where('full_name', 'like', $like)->orWhere('email', $email)
                ->when($byPhone, fn ($q) => $q->orWhere('phone', 'like', '%'.$digits))
                ->when(ctype_digit($term), fn ($q) => $q->orWhere('id', (int) $term))
                ->orWhereHas('user', fn ($u) => $u->where('name', 'like', $like)->orWhere('email', $email)
                    ->when($byPhone, fn ($u) => $u->orWhere('phone', 'like', '%'.$digits)));
        });
        $page = $q->orderBy('id')->paginate($r->integer('per_page', 20));

        return response()->json([
            'data' => collect($page->items())->map(fn (PatientProfile $p) => $this->summary($p)),
            'meta' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    /** POST /patients */
    public function store(AssistedPatientRequest $r, CreateAssistedPatient $service): JsonResponse
    {
        $patient = $service->handle($r->user(), $r->validated(), $r->ip());

        return response()->json(['data' => $this->summary($patient->load('user'))], 201);
    }

    private function summary(PatientProfile $p): array
    {
        return [
            'id' => (string) $p->id,
            'name' => $p->displayName(),
            'phone' => Mask::phone($p->contactPhone()),
            'email' => Mask::email($p->contactEmail()),
            'assisted' => $p->isAssisted(),
            'account_status' => $p->user?->status->value,
            'birth_year' => $p->date_of_birth?->year,
        ];
    }
}
