<?php

namespace App\Http\Controllers\Api\Auth;

use App\Models\DoctorProfile;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class ChangeEmailController
{
    public function __invoke(Request $request)
    {
        $data = $request->validate(['current_password' => 'required|string', 'email' => 'required|email|max:254|unique:users,email']);
        DB::transaction(function () use ($data, $request) {
            $user = User::lockForUpdate()->findOrFail($request->user()->id);
            if (! Hash::check($data['current_password'], $user->password)) {
                throw ValidationException::withMessages(['current_password' => 'Incorrect password.']);
            }
            DB::table('password_reset_tokens')->whereIn('email', [$user->email, mb_strtolower($data['email'])])->delete();
            $user->email = $data['email'];
            $user->email_verified_at = null;
            $user->save();
            DoctorProfile::where('user_id', $user->id)->update(['published_at' => null, 'version' => DB::raw('version + 1')]);
            Audit::record('user.email_changed', $user);
            $user->sendEmailVerificationNotification();
        });

        return response()->noContent();
    }
}
