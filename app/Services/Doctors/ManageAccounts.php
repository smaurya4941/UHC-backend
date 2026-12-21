<?php

namespace App\Services\Doctors;

use App\Enums\Role;
use App\Enums\UserStatus;
use App\Exceptions\ApiException;
use App\Models\DoctorProfile;
use App\Models\User;
use App\Notifications\StaffInvitation;
use App\Policies\AccountAdministrationPolicy;
use App\Support\Audit;
use App\Support\Settings;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ManageAccounts
{
    public function __construct(private AccountAdministrationPolicy $policy) {}

    private function invite(User $u): void
    {
        $token = Str::random(64);
        $hours = (int) Settings::get('doctor.invite_hours');
        DB::table('account_invitations')->updateOrInsert(['user_id' => $u->id], ['token_hash' => hash('sha256', $token), 'expires_at' => now()->addHours($hours), 'created_at' => now(), 'updated_at' => now()]);
        $u->notify(new StaffInvitation($token, $hours));
        Audit::record('user.invitation_sent', $u);
    }

    public function create(array $data, bool $doctor): User
    {
        return DB::transaction(function () use ($data, $doctor) {
            try {
                $u = User::create(['name' => $data['name'], 'email' => $data['email'], 'phone' => $data['phone'] ?? null, 'password' => $data['password'] ?? Str::random(64)]);
            } catch (UniqueConstraintViolationException) {
                throw ValidationException::withMessages(['email' => 'This email is already in use.']);
            }
            foreach ($doctor ? ['doctor'] : $data['roles'] as $role) {
                $u->assignRole(Role::from($role));
            }
            if ($doctor) {
                $d = DoctorProfile::create(['user_id' => $u->id, 'legal_name' => $u->name, 'slug' => (Str::slug($u->name) ?: 'doctor').'-'.$u->id]
                    + (config('uhc.doctor_verification') ? [] : ['verification_status' => 'verified']));
                $d->specializations()->sync($data['specializations'] ?? []);
                Audit::record('doctor.onboarded', $d);
            }
            if (isset($data['password'])) {
                // Simplified onboarding: the admin knows this person and sets the password; nothing is emailed,
                // so the email address counts as confirmed by the admin.
                $u->forceFill(['email_verified_at' => now()])->save();
                Audit::record('user.created_with_password', $u);
            } else {
                $this->invite($u);
            }
            Audit::record('user.roles_assigned', $u, after: ['roles' => array_column($u->roles(), 'value')]);

            return $u;
        });
    }

    /**
     * The admin sets a new password for a doctor (simplified onboarding: there is no invitation or reset email in the
     * admin flow). Any pending invitation is dropped and every session of that user is signed out. Audited, never logged.
     */
    public function setPassword(User $actor, User $u, string $password): void
    {
        if ($actor->is($u)) {
            throw new ApiException(409, 'SELF_PASSWORD', 'Change your own password on My account.');
        }
        DB::transaction(function () use ($u, $password) {
            $u->forceFill(['password' => $password, 'remember_token' => Str::random(60), 'email_verified_at' => $u->email_verified_at ?? now()])->save();
            DB::table('account_invitations')->where('user_id', $u->id)->delete();
            DB::table('sessions')->where('user_id', $u->id)->delete();
            Audit::record('user.password_set_by_admin', $u);
        });
    }

    public function accept(array $data): void
    {
        DB::transaction(function () use ($data) {
            $hash = hash('sha256', $data['token']);
            $id = DB::table('account_invitations')->where('token_hash', $hash)->value('user_id');
            $u = User::lockForUpdate()->find($id);
            $invite = DB::table('account_invitations')->where('token_hash', $hash)->where('expires_at', '>', now())->lockForUpdate()->first();
            if (! $invite || ! $u?->isActive()) {
                throw new ApiException(422, 'INVALID_INVITATION', 'Ask an administrator for a new invitation.');
            }
            $u->password = $data['password'];
            $u->email_verified_at = now();
            $u->save();
            DB::table('account_invitations')->where('user_id', $u->id)->delete();
            DB::table('password_reset_tokens')->where('email', $u->email)->delete();
            Audit::record('user.invitation_accepted', $u, actorId: $u->id);
        });
    }

    public function update(User $actor, User $target, array $data): void
    {
        DB::transaction(function () use ($actor, $target, $data) {
            $admins = User::withRole(Role::Admin)->where('status', 'active')
                ->whereNotIn('id', DB::table('account_invitations')->select('user_id'))
                ->orderBy('id')->lockForUpdate()->get();
            if (! $admins->contains('id', $actor->id)) {
                throw new ApiException(403, 'FORBIDDEN', 'An active administrator is required.');
            }
            $u = User::lockForUpdate()->findOrFail($target->id);
            $action = $data['action'];
            if ($action === 'resend') {
                if (! $u->isActive() || ! DB::table('account_invitations')->where('user_id', $u->id)->exists()) {
                    throw new ApiException(409, 'INVITATION_UNAVAILABLE', 'Only pending invitations can be resent.');
                }
                $this->invite($u);

                return;
            }
            $before = ['status' => $u->status->value, 'roles' => array_column($u->roles(), 'value')];
            if ($action === 'status') {
                if ($block = $this->policy->statusBlock($actor, $u, $data['status'], $admins->count() === 1 && $admins->contains('id', $u->id))) {
                    throw new ApiException(409, $block, 'Keep your account and at least one administrator active.');
                }
                $u->status = UserStatus::from($data['status']);
                $u->save();
                if (! $u->isActive()) {
                    $u->forceFill(['remember_token' => Str::random(60)])->save();
                    DoctorProfile::where('user_id', $u->id)->update(['published_at' => null, 'version' => DB::raw('version + 1')]);
                    DB::table('sessions')->where('user_id', $u->id)->delete();
                }
            } else {
                if ($block = $this->policy->rolesBlock($u, $data['roles'], $admins->count() === 1 && $admins->contains('id', $u->id))) {
                    throw new ApiException(409, $block, 'Keep one role per user and at least one active administrator.');
                }
                foreach ([Role::Receptionist, Role::Admin] as $role) {
                    if (in_array($role->value, $data['roles'])) {
                        $u->assignRole($role);
                    } else {
                        $u->removeRole($role);
                    }
                }
            }
            Audit::record('user.'.$action, $u, $before, ['status' => $u->status->value, 'roles' => array_column($u->roles(), 'value')], $data['reason']);
        }, 3);
    }
}
