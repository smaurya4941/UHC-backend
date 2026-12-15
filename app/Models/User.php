<?php

namespace App\Models;

use App\Enums\Permission;
use App\Enums\Role;
use App\Enums\UserStatus;
use App\Notifications\QueuedResetPassword;
use App\Notifications\QueuedVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable implements MustVerifyEmail
{
    /*
     * No HasApiTokens: browser auth is the Sanctum session cookie only (D-05). Without the
     * trait a bearer token can never authenticate a user.
     */
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * Only profile fields are mass assignable. `status`, roles, MFA columns and
     * `email_verified_at` are always set explicitly by trusted code.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'phone',
        'password',
    ];

    /** @var list<string> */
    protected $hidden = [
        'password',
        'remember_token',
        'mfa_secret',
        'mfa_recovery_codes',
    ];

    protected $attributes = [
        'status' => 'active',
        // Explicit defaults so a freshly created model knows its MFA state (strict mode).
        'mfa_secret' => null,
        'mfa_recovery_codes' => null,
        'mfa_confirmed_at' => null,
        'mfa_last_used_step' => null,
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password' => 'hashed',
            'status' => UserStatus::class,
            // Encrypted at rest with APP_KEY (Phase 4 §10).
            'mfa_secret' => 'encrypted',
            // List of SHA-256 hashes of unused recovery codes, encrypted.
            'mfa_recovery_codes' => 'encrypted:array',
            'mfa_confirmed_at' => 'datetime',
            'mfa_last_used_step' => 'integer',
        ];
    }

    // ---------------------------------------------------------------- relations

    public function roleRecords(): HasMany
    {
        return $this->hasMany(UserRole::class);
    }

    public function patientProfile(): HasOne
    {
        return $this->hasOne(PatientProfile::class);
    }

    public function consents(): HasMany
    {
        return $this->hasMany(Consent::class);
    }

    // ---------------------------------------------------------------- roles

    /** @return list<Role> */
    public function roles(): array
    {
        return $this->roleRecords->pluck('role')->all();
    }

    public function hasRole(Role|string ...$roles): bool
    {
        $wanted = array_map(fn ($r) => $r instanceof Role ? $r : Role::from($r), $roles);

        foreach ($this->roles() as $role) {
            if (in_array($role, $wanted, true)) {
                return true;
            }
        }

        return false;
    }

    public function isAdmin(): bool
    {
        return $this->hasRole(Role::Admin);
    }

    public function requiresEmailVerification(): bool
    {
        return $this->primaryRole() !== Role::Patient || config('uhc.patient_email_verification_required');
    }

    /** Idempotent: assigning an existing role is a no-op. */
    public function assignRole(Role $role): void
    {
        $this->roleRecords()->firstOrCreate(['role' => $role->value]);
        $this->unsetRelation('roleRecords');
    }

    public function removeRole(Role $role): void
    {
        $this->roleRecords()->where('role', $role->value)->delete();
        $this->unsetRelation('roleRecords');
    }

    /** The most privileged role decides the default dashboard. */
    public function primaryRole(): ?Role
    {
        $roles = $this->roles();
        usort($roles, fn (Role $a, Role $b) => $b->rank() <=> $a->rank());

        return $roles[0] ?? null;
    }

    public function scopeWithRole(Builder $query, Role $role): Builder
    {
        return $query->whereHas('roleRecords', fn ($q) => $q->where('role', $role->value));
    }

    // ---------------------------------------------------------------- permissions

    /**
     * Union of the permissions of all roles (Phase 2 §3.2 rule 5).
     *
     * @return list<Permission>
     */
    public function permissions(): array
    {
        $all = [];
        foreach ($this->roles() as $role) {
            foreach ($role->permissions() as $permission) {
                $all[$permission->value] = $permission;
            }
        }

        return array_values($all);
    }

    public function hasPermission(Permission|string $permission): bool
    {
        $wanted = $permission instanceof Permission ? $permission : Permission::from($permission);

        return in_array($wanted, $this->permissions(), true);
    }

    // ---------------------------------------------------------------- MFA

    public function hasMfaEnabled(): bool
    {
        return $this->mfa_confirmed_at !== null && $this->mfa_secret !== null;
    }

    /** Does policy demand MFA for this user (any role listed in config('uhc.mfa.roles'))? */
    public function requiresMfa(): bool
    {
        return (bool) config('uhc.mfa.enforce') && $this->hasRole(...config('uhc.mfa.roles'));
    }

    /** Privileged user who must finish MFA setup before using staff/doctor features. */
    public function needsMfaSetup(): bool
    {
        return $this->requiresMfa() && ! $this->hasMfaEnabled();
    }

    // ---------------------------------------------------------------- status

    public function isActive(): bool
    {
        return $this->status === UserStatus::Active;
    }

    // ---------------------------------------------------------------- notifications

    /** Queued so a mail outage never breaks registration (see Phase 2 §8). */
    public function sendEmailVerificationNotification(): void
    {
        $this->notify(new QueuedVerifyEmail);
    }

    public function sendPasswordResetNotification(#[\SensitiveParameter] $token): void
    {
        $this->notify(new QueuedResetPassword($token));
    }

    /** Store emails lower-cased so uniqueness is case-insensitive in practice. */
    protected function setEmailAttribute(string $value): void
    {
        $this->attributes['email'] = mb_strtolower(trim($value));
    }
}
