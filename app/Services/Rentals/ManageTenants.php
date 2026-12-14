<?php

namespace App\Services\Rentals;

use App\Exceptions\ApiException;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Tenant records (FR-ALL-014, Phase 8.6). A tenant is a contact record and does NOT need a UHC account.
 * Creating, verifying or linking a tenant never creates a user and never grants a role (RULE-RENT-11).
 * Verification is recorded offline first; here we store the reference, the verifier and the time.
 */
class ManageTenants
{
    /** @param array{name: string, phone: string, email?: string|null} $in */
    public function create(User $actor, array $in): Tenant
    {
        return DB::transaction(function () use ($actor, $in) {
            $t = Tenant::create(['name' => $in['name'], 'phone' => $in['phone'], 'email' => $in['email'] ?? null]);
            Audit::record('tenant.created', $t, null, ['verified' => false], null, $actor->id);

            return $t;
        });
    }

    /**
     * A change to name, phone or email makes the earlier identity check void: the tenant must be verified again
     * before any NEW tenancy. Existing tenancies and their agreed terms are untouched.
     *
     * @param  array{name?: string, phone?: string, email?: string|null}  $in
     */
    public function update(User $actor, Tenant $tenant, array $in): Tenant
    {
        return DB::transaction(function () use ($actor, $tenant, $in) {
            $t = Tenant::whereKey($tenant->id)->lockForUpdate()->firstOrFail();
            $t->fill(array_intersect_key($in, array_flip(['name', 'phone', 'email'])));
            $material = $t->isDirty(['name', 'phone', 'email']);
            $invalidated = $material && $t->isVerified();
            if ($invalidated) {
                $t->verified_at = null;
                $t->verified_by = null;
                $t->verification_reference = null;
            }
            $t->save();
            Audit::record($invalidated ? 'tenant.verification_voided' : 'tenant.updated', $t, null, ['verified' => $t->isVerified()], null, $actor->id);

            return $t;
        });
    }

    /** @param array{verification_reference: string} $in */
    public function verify(User $actor, Tenant $tenant, array $in): Tenant
    {
        return DB::transaction(function () use ($actor, $tenant, $in) {
            $t = Tenant::whereKey($tenant->id)->lockForUpdate()->firstOrFail();
            $before = ['verified' => $t->isVerified(), 'reference' => $t->verification_reference];
            $t->verified_at = now();
            $t->verified_by = $actor->id;
            $t->verification_reference = $in['verification_reference'];
            $t->save();
            Audit::record('tenant.verified', $t, $before, ['verified' => true, 'reference' => $t->verification_reference], null, $actor->id);

            return $t;
        });
    }

    /**
     * Link a verified tenant to an existing account (e.g. their own doctor profile). Matching phone or email
     * is NOT enough: staff confirm identity themselves (`identity_confirmed`), and one account links to one tenant.
     */
    public function linkUser(User $actor, Tenant $tenant, int $userId, bool $identityConfirmed): Tenant
    {
        return DB::transaction(function () use ($actor, $tenant, $userId, $identityConfirmed) {
            $t = Tenant::whereKey($tenant->id)->lockForUpdate()->firstOrFail();
            if (! $t->isVerified()) {
                throw new ApiException(409, 'TENANT_NOT_VERIFIED', 'Verify the tenant before linking an account.');
            }
            if (! $identityConfirmed) {
                throw ValidationException::withMessages(['identity_confirmed' => 'Confirm that you checked this person owns the account.']);
            }
            $user = User::whereKey($userId)->lockForUpdate()->first();
            if (! $user || ! $user->isActive()) {
                throw ValidationException::withMessages(['user_id' => 'Choose an active account.']);
            }
            if (Tenant::where('user_id', $user->id)->whereKeyNot($t->id)->exists()) {
                throw new ApiException(409, 'ACCOUNT_ALREADY_LINKED', 'That account is already linked to another tenant.');
            }
            $t->user_id = $user->id;
            $t->save();
            Audit::record('tenant.account_linked', $t, ['user_id' => null], ['user_id' => $user->id], null, $actor->id);

            return $t;
        });
    }
}
