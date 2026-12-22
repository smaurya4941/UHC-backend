<?php

namespace App\Providers;

use App\Enums\Permission;
use App\Models\User;
use App\Services\Auth\CompleteLogin;
use App\Support\Settings;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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
        $this->useReadCommitted();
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

    /**
     * Phase 4 §7: writers rely on current (locking) reads under READ COMMITTED, never on a snapshot taken
     * before a lock wait. Applied to every transaction on MySQL/MariaDB.
     */
    private function useReadCommitted(): void
    {
        $connection = DB::connection();
        if (in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            // Only before an outermost BEGIN: the setting cannot change inside a running transaction (nested ones are savepoints).
            $connection->beforeStartingTransaction(fn ($c) => $c->transactionLevel() === 0 ? $c->unprepared('SET TRANSACTION ISOLATION LEVEL READ COMMITTED') : null);
        }
    }

    private function isInternal(Request $request): bool
    {
        return in_array($request->ip(), ['127.0.0.1', '::1'], true);
    }

    private function registerRateLimiters(): void
    {
        // Guests sending rental enquiries: a burst limit per IP on every request. The hourly cap (FR-ENQ-014) counts only
        // accepted enquiries and lives in PublicClinicController::enquire.
        RateLimiter::for('rental-enquiry', fn (Request $request) => Limit::perMinute(30)->by($request->ip()));
        // Contact-us form: same idea (burst per IP here, hourly cap of accepted messages in ContactMessageController::store).
        RateLimiter::for('contact-message', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));

        // Every signed-in request, per account (the guest case never reaches here). Generous: it only stops runaway scripts.
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(240)->by('user:'.($request->user()?->id ?: $request->ip())));

        // Public pages and photos (Phase 10.4), per visitor IP. Next.js server-side rendering calls the backend directly from
        // this machine with no client address, so loopback calls are not counted: they come from our own server, and real
        // visitors arrive through the proxy with their own address in X-Forwarded-For.
        RateLimiter::for('public-read', fn (Request $request) => $this->isInternal($request) ? Limit::none() : Limit::perMinute(300)->by('read:'.$request->ip()));

        // Public searches that run real queries (doctor and clinic search, slots, next-slots): a stricter second limit.
        RateLimiter::for('public-search', fn (Request $request) => $this->isInternal($request) ? Limit::none() : Limit::perMinute(60)->by('search:'.$request->ip()));

        // Unauthenticated auth endpoints (register, login, forgot/reset password).
        RateLimiter::for('auth', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));

        // Creating bookings and reschedule requests (FR-AUTH-009): per account.
        // Razorpay webhooks (signed): generous, per sending IP, so a burst of retries is never dropped.
        RateLimiter::for('payment-webhook', fn (Request $request) => Limit::perMinute(300)->by('webhook:'.$request->ip()));
        // Opening checkout and verifying a payment: per account.
        RateLimiter::for('payment', fn (Request $request) => Limit::perMinute(20)->by('pay:'.($request->user()?->id ?? $request->ip())));
        RateLimiter::for('booking', fn (Request $request) => Limit::perMinute(10)->by('user:'.($request->user()?->id ?? $request->ip())));

        // MFA codes are only 6 digits: 5 tries a minute per account (per IP when unknown).
        RateLimiter::for('mfa', function (Request $request) {
            $pending = $request->hasSession() ? $request->session()->get(CompleteLogin::PENDING_MFA_KEY) : null;
            $key = $request->user()?->id ?? ($pending['user_id'] ?? null);

            return Limit::perMinute(5)->by($key ? 'user:'.$key : 'ip:'.$request->ip());
        });
    }
}
