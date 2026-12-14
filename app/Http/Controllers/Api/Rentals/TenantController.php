<?php

namespace App\Http\Controllers\Api\Rentals;

use App\Http\Controllers\Controller;
use App\Http\Resources\RentalPresenter as P;
use App\Models\ClinicAllocation;
use App\Models\Tenant;
use App\Services\Rentals\ManageTenants;
use App\Support\Phone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Admin tenant records (permission rentals.manage). No account is created and no role is granted. */
class TenantController extends Controller
{
    public function __construct(private ManageTenants $tenants) {}

    /** Normalise only what was sent, so a PATCH that omits the phone does not turn it into an invalid null. */
    private function normalized(Request $r): void
    {
        if ($r->has('phone')) {
            $r->merge(['phone' => Phone::normalize($r->input('phone'))]);
        }
        if ($r->has('email')) {
            $r->merge(['email' => is_string($r->input('email')) ? (mb_strtolower(trim($r->input('email'))) ?: null) : $r->input('email')]);
        }
    }

    public function index(Request $r): JsonResponse
    {
        $r->validate(['q' => 'nullable|string|max:100', 'verified' => 'nullable|boolean', 'page' => 'integer|min:1', 'per_page' => 'integer|between:1,100']);
        $page = Tenant::query()
            ->when($r->query('q'), fn ($q, $t) => $q->where(fn ($q) => $q->where('name', 'like', '%'.$t.'%')->orWhere('email', 'like', '%'.$t.'%')
                ->orWhere('phone', 'like', '%'.preg_replace('/\D+/', '', $t).'%')))
            ->when($r->query('verified') !== null, fn ($q) => $r->boolean('verified') ? $q->whereNotNull('verified_at') : $q->whereNull('verified_at'))
            ->orderBy('name')->orderBy('id')->paginate($r->integer('per_page', 20));

        return response()->json(P::page($page, fn ($t) => P::tenant($t)));
    }

    public function show(Tenant $tenant): JsonResponse
    {
        $allocations = ClinicAllocation::with('clinic')->where('tenant_id', $tenant->id)->orderByDesc('starts_on')->get();

        return response()->json(['data' => P::tenant($tenant) + ['allocations' => $allocations->map(fn ($a) => P::allocation($a))->values()]]);
    }

    public function store(Request $r): JsonResponse
    {
        $this->normalized($r);
        $in = $r->validate(['name' => 'required|string|min:2|max:150', 'phone' => ['required', 'string', 'regex:'.Phone::PATTERN], 'email' => 'nullable|email|max:254']);

        return response()->json(['data' => P::tenant($this->tenants->create($r->user(), $in))], 201);
    }

    public function update(Request $r, Tenant $tenant): JsonResponse
    {
        $this->normalized($r);
        $in = $r->validate(['name' => 'sometimes|string|min:2|max:150', 'phone' => ['sometimes', 'string', 'regex:'.Phone::PATTERN], 'email' => 'sometimes|nullable|email|max:254']);

        return response()->json(['data' => P::tenant($this->tenants->update($r->user(), $tenant, $in))]);
    }

    public function verify(Request $r, Tenant $tenant): JsonResponse
    {
        $in = $r->validate(['verification_reference' => 'required|string|min:3|max:150']);

        return response()->json(['data' => P::tenant($this->tenants->verify($r->user(), $tenant, $in))]);
    }

    /** POST /admin/tenants/{id}/link-user {user_id, identity_confirmed} */
    public function linkUser(Request $r, Tenant $tenant): JsonResponse
    {
        $in = $r->validate(['user_id' => 'required|integer|min:1', 'identity_confirmed' => 'required|boolean']);

        return response()->json(['data' => P::tenant($this->tenants->linkUser($r->user(), $tenant, (int) $in['user_id'], (bool) $in['identity_confirmed']))]);
    }
}
