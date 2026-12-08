<?php

namespace App\Http\Controllers\Api\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\UpdateProfileRequest;
use App\Http\Resources\UserResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class ProfileController extends Controller
{
    /** GET /api/v1/auth/me (FR-AUTH-08) */
    public function show(Request $request): UserResource
    {
        return new UserResource($request->user()->load('roleRecords', 'patientProfile'));
    }

    /** PATCH /api/v1/auth/me */
    public function update(UpdateProfileRequest $request): UserResource
    {
        $user = $request->user();
        $data = $request->validated();

        DB::transaction(function () use ($user, $data) {
            $user->fill(array_intersect_key($data, array_flip(['name', 'phone'])))->save();

            if ($profile = $user->patientProfile) {
                $profile->fill(array_intersect_key($data, array_flip([
                    'date_of_birth', 'gender', 'address', 'emergency_contact_name', 'emergency_contact_phone',
                ])))->save();
            }
        });

        return new UserResource($user->fresh()->load('roleRecords', 'patientProfile'));
    }

    /** PUT /api/v1/auth/password */
    public function updatePassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'confirmed', Password::min(8)->mixedCase()->numbers(), 'different:current_password'],
        ]);

        $user = $request->user();

        if (! Hash::check($validated['current_password'], $user->password)) {
            throw ValidationException::withMessages(['current_password' => 'The current password is incorrect.']);
        }

        $user->forceFill(['password' => $validated['password']])->save();

        // Sign out other devices that use this account.
        DB::table('sessions')
            ->where('user_id', $user->id)
            ->when($request->hasSession(), fn ($q) => $q->where('id', '!=', $request->session()->getId()))
            ->delete();

        return response()->json(['message' => 'Password updated.']);
    }
}
