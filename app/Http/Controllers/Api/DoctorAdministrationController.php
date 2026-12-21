<?php

namespace App\Http\Controllers\Api;

use App\Enums\Role;
use App\Http\Requests\StaffAccountRequest;
use App\Models\ConsultationRoom;
use App\Models\DoctorProfile;
use App\Models\Language;
use App\Models\Specialization;
use App\Models\User;
use App\Policies\AccountAdministrationPolicy;
use App\Services\Doctors\ManageAccounts;
use App\Services\Doctors\SaveSpecialization;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Password;

class DoctorAdministrationController
{
    public function create(StaffAccountRequest $r, ManageAccounts $service)
    {
        $doctor = $r->routeIs('admin.onboard');
        $data = $r->validated();
        $u = $service->create($data, $doctor);

        return response()->json(['data' => ['id' => (string) $u->id, 'slug' => DoctorProfile::where('user_id', $u->id)->value('slug'), 'allowed_actions' => isset($data['password']) ? [] : ['resend']]], 201);
    }

    /** POST /admin/doctors/{doctor}/password: the admin sets a new sign-in password for the doctor. */
    public function password(Request $r, DoctorProfile $doctor, ManageAccounts $service)
    {
        $data = $r->validate(['password' => ['required', 'confirmed', Password::min(8)->mixedCase()->numbers()]]);
        $service->setPassword($r->user(), $doctor->user, $data['password']);

        return response()->noContent();
    }

    public function accept(StaffAccountRequest $r, ManageAccounts $service)
    {
        $service->accept($r->validated());

        return response()->noContent();
    }

    public function update(StaffAccountRequest $r, User $user, ManageAccounts $service)
    {
        $data = $r->validated();
        $service->update($r->user(), $user, $data);

        return response()->noContent();
    }

    public function users(Request $r)
    {
        $r->validate(['q' => 'nullable|string|max:150', 'page' => 'integer|min:1', 'per_page' => 'integer|between:1,100']);
        $patients = $r->routeIs('admin.patients');
        $q = User::with('roleRecords');
        if ($patients) {
            $q->withRole(Role::Patient);
        } else {
            $q->whereHas('roleRecords', fn ($q) => $q->whereIn('role', ['doctor', 'admin', 'receptionist']));
        }
        if ($term = $r->query('q')) {
            $q->where(fn ($q) => $q->where('name', 'like', '%'.$term.'%')->orWhere('email', 'like', '%'.$term.'%')->orWhere('phone', 'like', '%'.$term.'%'));
        }
        $adminIds = User::withRole(Role::Admin)->where('status', 'active')->whereNotIn('id', DB::table('account_invitations')->select('user_id'))->pluck('id');
        $pending = DB::table('account_invitations')->pluck('user_id')->flip();
        $p = $q->orderBy('name')->orderBy('id')->paginate(min(100, max(1, $r->integer('per_page', 20))));

        return ['data' => collect($p->items())->map(function ($u) use ($r, $patients, $adminIds, $pending) {
            $actions = $patients ? [] : ['roles', 'status'];
            if (! $patients && $pending->has($u->id) && $u->isActive()) {
                $actions[] = 'resend';
            }

            $last = $adminIds->count() === 1 && $adminIds->contains($u->id);
            $blocked = [];
            $policy = app(AccountAdministrationPolicy::class);
            if ($reason = $policy->statusBlock($r->user(), $u, 'suspended', $last)) {
                $blocked['suspend'] = $reason;
            }
            if ($last) {
                $blocked['remove_admin'] = 'LAST_ADMIN';
            }

            return ['last_login_at' => $u->last_login_at, 'email_verified' => $u->hasVerifiedEmail(), 'id' => (string) $u->id, 'name' => $u->name, 'email' => $u->email, 'phone' => $u->phone, 'status' => $u->status->value, 'roles' => array_column($u->roles(), 'value'), 'allowed_actions' => $actions, 'blocked_reason' => (object) $blocked];
        }), 'meta' => ['page' => $p->currentPage(), 'per_page' => $p->perPage(), 'total' => $p->total()]];
    }

    public function catalog(Request $r)
    {
        $model = match ($r->route('catalog')) {
            'languages' => Language::class,'rooms' => ConsultationRoom::class,default => Specialization::class
        };
        $q = $model::orderBy('name');
        if ($model === Specialization::class && $r->routeIs('admin.catalog')) {
            $q->withCount('doctors');
        }
        if (! $r->routeIs('admin.catalog')) {
            $q->where('active', true);
        }
        $p = $q->paginate(min(100, max(1, $r->integer('per_page', 100))));

        return ['data' => collect($p->items())->map(fn ($s) => ['id' => (string) $s->id, 'name' => $s->name, 'slug' => $s->slug, 'active' => (bool) $s->active, 'doctors_count' => $s->getAttributes()['doctors_count'] ?? null, 'allowed_actions' => $r->routeIs('admin.catalog') && $s instanceof Specialization ? ['edit'] : []]), 'meta' => ['page' => $p->currentPage(), 'per_page' => $p->perPage(), 'total' => $p->total()]];
    }

    public function specialization(Request $r, SaveSpecialization $service, ?Specialization $specialization = null)
    {
        $data = $r->validate(['name' => 'required|string|max:120', 'active' => 'required|boolean']);
        $s = $service->run($specialization, $data);

        return response()->json(['data' => ['id' => (string) $s->id, 'name' => $s->name, 'allowed_actions' => ['edit']]]);
    }
}
