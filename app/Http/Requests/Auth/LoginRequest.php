<?php

namespace App\Http\Requests\Auth;

use App\Exceptions\ApiException;
use App\Models\User;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LoginRequest extends FormRequest
{
    private const MAX_ATTEMPTS = 5;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email', 'max:254'],
            'password' => ['required', 'string', 'max:255'],
            'remember' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * Check email + password WITHOUT signing in (MFA may still be needed), with brute-force
     * protection (FR-AUTH-002, FR-AUTH-009). The same generic message covers a wrong password,
     * an unknown email and a suspended/inactive account, so attackers can't discover accounts.
     */
    public function validateCredentials(): User
    {
        $this->ensureIsNotRateLimited();

        $email = mb_strtolower(trim((string) $this->input('email')));
        $password = (string) $this->input('password');
        $user = User::query()->where('email', $email)->first();

        // Hash even when the user doesn't exist, so response time doesn't reveal it.
        $passwordOk = Hash::check($password, $user?->password ?? self::dummyHash());

        if (! $user || ! $passwordOk || ! $user->isActive() || DB::table('account_invitations')->where('user_id', $user->id)->exists()) {
            RateLimiter::hit($this->throttleKey(), 60);

            throw ValidationException::withMessages([
                'email' => 'These credentials do not match our records.',
            ]);
        }

        RateLimiter::clear($this->throttleKey());

        if (Hash::needsRehash($user->password)) {
            $user->forceFill(['password' => $password])->saveQuietly();
        }

        return $user;
    }

    private function ensureIsNotRateLimited(): void
    {
        if (! RateLimiter::tooManyAttempts($this->throttleKey(), self::MAX_ATTEMPTS)) {
            return;
        }

        event(new Lockout($this));

        $seconds = RateLimiter::availableIn($this->throttleKey());

        throw new ApiException(429, 'TOO_MANY_ATTEMPTS', "Too many login attempts. Please try again in {$seconds} seconds.");
    }

    private function throttleKey(): string
    {
        return Str::transliterate(Str::lower((string) $this->input('email')).'|'.$this->ip());
    }

    private static function dummyHash(): string
    {
        static $hash = null;

        return $hash ??= Hash::make(Str::random(32));
    }
}
