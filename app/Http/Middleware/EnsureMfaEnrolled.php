<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `mfa` middleware. A privileged user (admin, receptionist, doctor) who has not finished MFA
 * setup can still use their own account endpoints (/auth/*) but nothing else, so a stolen
 * password alone never reaches staff or clinical features (Phase 4 §10).
 *
 * Users who HAVE MFA always passed the code at sign-in (MfaChallengeController), so there is
 * nothing more to check for them here.
 */
class EnsureMfaEnrolled
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->needsMfaSetup()) {
            throw new ApiException(403, 'MFA_SETUP_REQUIRED', 'Set up two-step verification to continue.');
        }

        return $next($request);
    }
}
