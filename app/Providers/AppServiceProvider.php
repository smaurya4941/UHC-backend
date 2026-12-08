<?php

namespace App\Providers;

use App\Enums\Permission;
use App\Models\User;
use App\Services\Auth\CompleteLogin;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // Catch N+1 queries, silently discarded attributes and missing attributes during development.
        Model::shouldBeStrict(! $this->app->isProduction());

        $this->registerPermissionGates();
        $this->registerRateLimiters();
    }

    /**
     * One Gate per App\Enums\Permission case, named by its value:
     *   Route::middleware('can:settings.manage'), Gate::allows('settings.manage'), @can in tests.
     * Deny by default: inactive users and unknown abilities never pass.
     */
    private function registerPermissionGates(): void
    {
        foreach (Permission::cases() as $permission) {
            Gate::define(
                $permission->value,
                fn (User $user) => $user->isActive() && $user->hasPermission($permission),
            );
        }
    }

    private function registerRateLimiters(): void
    {
        // Default limit for API traffic.
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(120)->by($request->user()?->id ?: $request->ip()));

        // Unauthenticated auth endpoints (register, login, forgot/reset password).
        RateLimiter::for('auth', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));

        // MFA codes are only 6 digits: 5 tries a minute per account (per IP when unknown).
        RateLimiter::for('mfa', function (Request $request) {
            $pending = $request->hasSession() ? $request->session()->get(CompleteLogin::PENDING_MFA_KEY) : null;
            $key = $request->user()?->id ?? ($pending['user_id'] ?? null);

            return Limit::perMinute(5)->by($key ? 'user:'.$key : 'ip:'.$request->ip());
        });
    }
}
