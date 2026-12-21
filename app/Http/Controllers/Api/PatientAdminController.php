<?php

namespace App\Http\Controllers\Api;

use App\Enums\Gender;
use App\Models\PatientProfile;
use App\Support\Audit;
use App\Support\Phone;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Admin patient records (`users.manage`, 21 Dec 2026): self-registered patients and assisted records made by reception.
 * Identity and contact details only. Clinical content (reason for visit, prescriptions) is never returned here
 * (RULE-SEC-02); the admin sees a patient's appointments through GET /appointments?patient_id=.
 * Account status (suspend/activate) uses PATCH /admin/users/{user_id} with action=status.
 */
class PatientAdminController
{
    public function index(Request $r): JsonResponse
    {
        $r->validate(['q' => 'nullable|string|max:150', 'account' => 'nullable|in:registered,assisted', 'page' => 'integer|min:1', 'per_page' => 'integer|between:1,100']);
        $q = PatientProfile::with('user')->withCount('appointments')->withMax('appointments', 'starts_at');
        if ($term = $r->query('q')) {
            $like = '%'.$term.'%';
            $q->where(fn ($q) => $q->where('full_name', 'like', $like)->orWhere('phone', 'like', $like)->orWhere('email', 'like', $like)
                ->orWhereHas('user', fn ($u) => $u->where('name', 'like', $like)->orWhere('email', 'like', $like)->orWhere('phone', 'like', $like)));
        }
        if ($account = $r->query('account')) {
            $account === 'assisted' ? $q->whereNull('user_id') : $q->whereNotNull('user_id');
        }
        $p = $q->orderByDesc('id')->paginate($r->integer('per_page', 20));

        return response()->json([
            'data' => collect($p->items())->map(fn (PatientProfile $pp) => $this->shape($pp)),
            'meta' => ['page' => $p->currentPage(), 'per_page' => $p->perPage(), 'total' => $p->total()],
        ]);
    }

    public function show(PatientProfile $patient): JsonResponse
    {
        $patient->load('user')->loadCount('appointments')->loadMax('appointments', 'starts_at');

        return response()->json(['data' => $this->shape($patient)]);
    }

    /**
     * PATCH /admin/patients/{patient}: edit identity and contact details. For a registered patient the name and phone
     * live on the login account; the sign-in email is not editable here. Only changed field names are audited.
     */
    public function update(Request $r, PatientProfile $patient): JsonResponse
    {
        $r->merge(array_map(fn ($v) => Phone::normalize($v), $r->only(['phone', 'emergency_contact_phone'])));
        $registered = $patient->user_id !== null;
        $data = $r->validate([
            'name' => 'sometimes|required|string|min:2|max:150',
            'phone' => ['sometimes', $registered ? 'nullable' : 'required', 'string', 'regex:'.Phone::PATTERN],
            'email' => $registered ? 'prohibited' : 'sometimes|nullable|email|max:254',
            'date_of_birth' => 'sometimes|nullable|date_format:Y-m-d|after:1900-01-01|before:today',
            'gender' => ['sometimes', 'nullable', Rule::enum(Gender::class)],
            'address' => 'sometimes|nullable|string|max:255',
            'emergency_contact_name' => 'sometimes|nullable|string|max:150',
            'emergency_contact_phone' => ['sometimes', 'nullable', 'string', 'regex:'.Phone::PATTERN],
        ], ['phone.regex' => 'Enter a valid Indian mobile number.', 'emergency_contact_phone.regex' => 'Enter a valid Indian mobile number.',
            'email.prohibited' => 'The sign-in email of a registered patient cannot be changed here.']);

        DB::transaction(function () use ($patient, $data, $registered) {
            $p = PatientProfile::with('user')->lockForUpdate()->findOrFail($patient->id);
            $changed = [];
            if ($registered) {
                $p->user->fill(array_intersect_key($data, array_flip(['name', 'phone'])));
                $changed = array_keys($p->user->getDirty());
                $p->user->save();
            } else {
                if (array_key_exists('name', $data)) {
                    $p->full_name = $data['name'];
                }
                foreach (['phone', 'email'] as $k) {
                    if (array_key_exists($k, $data)) {
                        $p->{$k} = $data[$k];
                    }
                }
            }
            $p->fill(array_intersect_key($data, array_flip(['date_of_birth', 'gender', 'address', 'emergency_contact_name', 'emergency_contact_phone'])));
            $changed = array_values(array_unique([...$changed, ...array_map(fn ($k) => $k === 'full_name' ? 'name' : $k, array_keys($p->getDirty()))]));
            $p->save();
            if ($changed !== []) {
                // Field names only: no personal values in the audit trail.
                Audit::record('patient.updated_by_admin', $p, null, ['fields' => $changed]);
            }
        });

        return $this->show($patient->fresh());
    }

    /** @return array<string, mixed> */
    private function shape(PatientProfile $p): array
    {
        $u = $p->user;
        $last = $p->getAttribute('appointments_max_starts_at');

        return [
            'id' => (string) $p->id,
            'name' => $p->displayName(),
            'email' => $u?->email ?? $p->email,
            'phone' => $u?->phone ?? $p->phone,
            'registered' => $u !== null,
            'account' => $u ? [
                'user_id' => (string) $u->id, 'status' => $u->status->value, 'email_verified' => $u->hasVerifiedEmail(),
                'last_login_at' => $u->last_login_at?->toIso8601String(), 'created_at' => $u->created_at?->toIso8601String(),
            ] : null,
            'date_of_birth' => $p->date_of_birth?->toDateString(),
            'gender' => $p->gender?->value,
            'address' => $p->address,
            'emergency_contact_name' => $p->emergency_contact_name,
            'emergency_contact_phone' => $p->emergency_contact_phone,
            'appointments_count' => (int) ($p->appointments_count ?? 0),
            'last_appointment_at' => $last ? CarbonImmutable::parse($last, 'UTC')->toIso8601String() : null,
            'created_at' => $p->created_at?->toIso8601String(),
        ];
    }
}
