<?php

namespace App\Http\Controllers\Api\Auth;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\Auth\CompleteLogin;
use App\Services\Auth\TotpMfa;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class MfaChallengeController extends Controller
{
    /**
     * POST /api/v1/auth/mfa/challenge {code} or {recovery_code}
     * Second sign-in step after POST /auth/login answered {mfa_required: true}.
     */
    public function __invoke(Request $request, CompleteLogin $completeLogin, TotpMfa $mfa): UserResource
    {
        $request->validate([
            'code' => ['required_without:recovery_code', 'nullable', 'string', 'max:12'],
            'recovery_code' => ['required_without:code', 'nullable', 'string', 'max:20'],
        ]);

        $pending = $completeLogin->pendingMfaUser($request);
        $user = $pending ? User::find($pending['user_id']) : null;

        // Expired challenge, or the account was suspended/MFA reset in the meantime.
        if (! $user || ! $user->isActive() || ! $user->hasMfaEnabled()) {
            throw new ApiException(401, 'MFA_CHALLENGE_EXPIRED', 'Your sign-in has expired. Please sign in again.');
        }

        $ok = $request->filled('code')
            ? $mfa->verify($user, (string) $request->input('code'))
            : $mfa->useRecoveryCode($user, (string) $request->input('recovery_code'));

        if (! $ok) {
            $field = $request->filled('code') ? 'code' : 'recovery_code';
            throw ValidationException::withMessages([$field => 'That code is not valid.']);
        }

        return new UserResource($completeLogin->handle($request, $user, (bool) $pending['remember']));
    }
}
