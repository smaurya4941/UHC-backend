<?php

namespace App\Http\Controllers\Api\Auth;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\MfaRequest;
use App\Http\Resources\UserResource;
use App\Services\Auth\TotpMfa;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

/**
 * MFA self-service for the signed-in user. Responses that contain the secret or recovery
 * codes are marked no-store so no proxy or browser cache keeps them.
 */
class MfaController extends Controller
{
    public function __construct(private readonly TotpMfa $mfa) {}

    /** POST /api/v1/auth/mfa/setup {password} → secret + QR for the authenticator app */
    public function setup(MfaRequest $request): JsonResponse
    {
        $user = $request->user();

        if ($user->hasMfaEnabled()) {
            throw new ApiException(409, 'MFA_ALREADY_ENABLED', 'Two-step verification is already on.');
        }

        return $this->noStore(['data' => $this->mfa->begin($user)]);
    }

    /** POST /api/v1/auth/mfa/confirm {code} → recovery codes, shown once */
    public function confirm(MfaRequest $request): JsonResponse
    {
        $user = $request->user();

        if ($user->hasMfaEnabled()) {
            throw new ApiException(409, 'MFA_ALREADY_ENABLED', 'Two-step verification is already on.');
        }
        if ($user->mfa_secret === null) {
            throw new ApiException(409, 'MFA_SETUP_NOT_STARTED', 'Start the setup again.');
        }

        $codes = $this->mfa->confirm($user, (string) $request->validated('code'));
        if ($codes === null) {
            throw ValidationException::withMessages(['code' => 'That code is not valid. Check the time on your phone and try again.']);
        }

        if ($request->hasSession()) {
            $request->session()->regenerate(); // privilege level changed
        }

        return $this->noStore([
            'data' => [
                'recovery_codes' => $codes,
                'user' => new UserResource($user->fresh()->load('roleRecords', 'patientProfile')),
            ],
        ]);
    }

    /** POST /api/v1/auth/mfa/recovery-codes {password, code} → new set; old codes stop working */
    public function regenerateRecoveryCodes(MfaRequest $request): JsonResponse
    {
        $user = $request->user();
        $this->ensureEnabledAndCodeValid($user, (string) $request->validated('code'));

        return $this->noStore(['data' => ['recovery_codes' => $this->mfa->regenerateRecoveryCodes($user)]]);
    }

    /** DELETE /api/v1/auth/mfa {password, code}: only for users whose roles don't require MFA */
    public function destroy(MfaRequest $request): UserResource
    {
        $user = $request->user();

        if ($user->requiresMfa()) {
            throw new ApiException(403, 'MFA_REQUIRED_FOR_ROLE', 'Two-step verification is required for your role and cannot be turned off.');
        }

        $this->ensureEnabledAndCodeValid($user, (string) $request->validated('code'));
        $this->mfa->disable($user);

        return new UserResource($user->fresh()->load('roleRecords', 'patientProfile'));
    }

    private function ensureEnabledAndCodeValid($user, string $code): void
    {
        if (! $user->hasMfaEnabled()) {
            throw new ApiException(409, 'MFA_NOT_ENABLED', 'Two-step verification is not on.');
        }
        if (! $this->mfa->verify($user, $code)) {
            throw ValidationException::withMessages(['code' => 'That code is not valid.']);
        }
    }

    /** @param array<string, mixed> $body */
    private function noStore(array $body): JsonResponse
    {
        return response()->json($body)->header('Cache-Control', 'no-store, private');
    }
}
