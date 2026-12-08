<?php

namespace App\Http\Controllers\Api\Auth;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Resources\UserResource;
use App\Services\Auth\CompleteLogin;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;

class SessionController extends Controller
{
    /**
     * POST /api/v1/auth/login
     * 200 {data: user}                    → signed in
     * 200 {data: {mfa_required: true}}    → password OK; POST /auth/mfa/challenge next
     */
    public function store(LoginRequest $request, CompleteLogin $completeLogin): UserResource|JsonResponse
    {
        $user = $request->validateCredentials();
        $remember = $request->boolean('remember');

        if ($user->hasMfaEnabled()) {
            if (! $request->hasSession()) {
                // Only reachable by non-browser clients, which V1 does not support (D-05).
                throw new ApiException(400, 'SESSION_REQUIRED', 'Sign in from the UHC website.');
            }

            $completeLogin->startMfaChallenge($request, $user, $remember);

            return response()->json(['data' => ['mfa_required' => true]]);
        }

        return new UserResource($completeLogin->handle($request, $user, $remember));
    }

    /** POST /api/v1/auth/logout → 204 */
    public function destroy(Request $request): Response
    {
        Auth::guard('web')->logout();

        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return response()->noContent();
    }
}
