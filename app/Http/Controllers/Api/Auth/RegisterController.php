<?php

namespace App\Http\Controllers\Api\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\RegisterPatientRequest;
use App\Http\Resources\UserResource;
use App\Services\Auth\RegisterPatient;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;

class RegisterController extends Controller
{
    /** POST /api/v1/auth/register: patient self-registration (FR-AUTH-01). */
    public function __invoke(RegisterPatientRequest $request, RegisterPatient $registerPatient): JsonResponse
    {
        $user = $registerPatient->handle($request->safe()->only(['name', 'email', 'phone', 'password']), $request->ip());

        Auth::guard('web')->login($user);
        if ($request->hasSession()) {
            $request->session()->regenerate();
        }

        $user->load('roleRecords', 'patientProfile');

        return (new UserResource($user))
            ->additional(['message' => $user->requiresEmailVerification()
                ? 'Account created. Please check your email to verify your address.'
                : 'Account created.'])
            ->response()
            ->setStatusCode(201);
    }
}
