<?php

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

/**
 * The last step of every successful sign-in (password-only, or password + MFA):
 * start the authenticated session with a NEW id (prevents session fixation).
 */
class CompleteLogin
{
    public const PENDING_MFA_KEY = 'auth.mfa_pending';

    public function handle(Request $request, User $user, bool $remember = false): User
    {
        Auth::guard('web')->login($user, $remember);

        if ($request->hasSession()) {
            $request->session()->forget(self::PENDING_MFA_KEY);
            $request->session()->regenerate();
        }

        $user->forceFill(['last_login_at' => now()])->saveQuietly();
        Log::info('auth.login', ['user_id' => $user->id, 'mfa' => $user->hasMfaEnabled()]);

        return $user->load('roleRecords', 'patientProfile');
    }

    /** Remember "password OK, waiting for the MFA code" in the (not yet authenticated) session. */
    public function startMfaChallenge(Request $request, User $user, bool $remember): void
    {
        $request->session()->regenerate();
        $request->session()->put(self::PENDING_MFA_KEY, [
            'user_id' => $user->id,
            'remember' => $remember,
            'expires_at' => now()->addMinutes((int) config('uhc.mfa.challenge_ttl_minutes', 5))->getTimestamp(),
        ]);
    }

    /** The user waiting for MFA, or null if there is none or it expired. */
    public function pendingMfaUser(Request $request): ?array
    {
        if (! $request->hasSession()) {
            return null;
        }

        $pending = $request->session()->get(self::PENDING_MFA_KEY);
        if (! is_array($pending) || ($pending['expires_at'] ?? 0) < now()->getTimestamp()) {
            $request->session()->forget(self::PENDING_MFA_KEY);

            return null;
        }

        return $pending;
    }
}
