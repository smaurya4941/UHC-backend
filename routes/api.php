<?php

use App\Http\Controllers\Api\Auth\ChangeEmailController;
use App\Http\Controllers\Api\Auth\EmailVerificationController;
use App\Http\Controllers\Api\Auth\MfaChallengeController;
use App\Http\Controllers\Api\Auth\MfaController;
use App\Http\Controllers\Api\Auth\PasswordResetController;
use App\Http\Controllers\Api\Auth\ProfileController;
use App\Http\Controllers\Api\Auth\RegisterController;
use App\Http\Controllers\Api\Auth\SessionController;
use App\Http\Controllers\Api\DoctorAdministrationController;
use App\Http\Controllers\Api\DoctorController;
use App\Http\Controllers\Api\Public\SiteController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| UHC API routes: all prefixed with /api/v1 (bootstrap/app.php)
|--------------------------------------------------------------------------
| Full list with request/response shapes: docs/reference/api-reference.md
|
| Middleware layers for signed-in routes:
|   auth:sanctum  session cookie (401 UNAUTHENTICATED)
|   active        suspended/inactive accounts are cut off (403 ACCOUNT_INACTIVE)
|   mfa           privileged users must have finished MFA setup (403 MFA_SETUP_REQUIRED)
|   can:<perm>    coarse capability from App\Enums\Permission (403 FORBIDDEN)
|   + Policies    record-level checks inside controllers (module phases)
*/

// ---------------------------------------------------------------- public
Route::get('/site-info', SiteController::class)->name('site-info');
Route::get('/doctors', [DoctorController::class, 'index']);
Route::get('/doctors/{slug}', [DoctorController::class, 'show']);
Route::get('/doctors/{slug}/photo', [DoctorController::class, 'photo']);
Route::get('/doctors/{slug}/slots', [DoctorController::class, 'slots']);
Route::get('/{catalog}', [DoctorAdministrationController::class, 'catalog'])->whereIn('catalog', ['languages', 'specializations']);
Route::post('/auth/set-password', [DoctorAdministrationController::class, 'accept'])->middleware('throttle:auth')->name('invitation.accept');

// ---------------------------------------------------------------- auth (guest)
Route::prefix('auth')->name('auth.')->group(function () {
    Route::middleware('throttle:auth')->group(function () {
        Route::post('/register', RegisterController::class)->name('register');
        Route::post('/login', [SessionController::class, 'store'])->name('login');
        Route::post('/forgot-password', [PasswordResetController::class, 'sendLink'])->name('password.email');
        Route::post('/reset-password', [PasswordResetController::class, 'reset'])->name('password.store');
    });

    // Second sign-in step (password already checked; state lives in the session).
    Route::post('/mfa/challenge', MfaChallengeController::class)
        ->middleware('throttle:mfa')
        ->name('mfa.challenge');

    Route::get('/email/verify/{id}/{hash}', [EmailVerificationController::class, 'verify'])
        ->middleware(['signed:relative', 'throttle:6,1'])
        ->name('verification.verify');
});

// ---------------------------------------------------------------- signed in: own account
// Reachable before MFA setup, so a privileged user can finish setting it up.
Route::middleware(['auth:sanctum', 'active'])->prefix('auth')->name('auth.')->group(function () {
    Route::get('/me', [ProfileController::class, 'show'])->name('me');
    Route::patch('/me', [ProfileController::class, 'update'])->name('me.update');
    Route::put('/password', [ProfileController::class, 'updatePassword'])->name('password.update');
    Route::post('/logout', [SessionController::class, 'destroy'])->name('logout');
    Route::post('/email/verification-notification', [EmailVerificationController::class, 'resend'])
        ->middleware('throttle:6,1')
        ->name('verification.send');

    Route::middleware('throttle:mfa')->prefix('mfa')->name('mfa.')->group(function () {
        Route::post('/setup', [MfaController::class, 'setup'])->name('setup');
        Route::post('/confirm', [MfaController::class, 'confirm'])->name('confirm');
        Route::post('/recovery-codes', [MfaController::class, 'regenerateRecoveryCodes'])->name('recovery-codes');
        Route::delete('/', [MfaController::class, 'destroy'])->name('disable');
    });
});

// ---------------------------------------------------------------- signed in: application
// Every module route (Phases 6–9) goes inside this group.
Route::middleware(['auth:sanctum', 'active', 'mfa', 'cache.headers:private;no_store'])->group(function () {
    Route::put('/auth/email', ChangeEmailController::class)->middleware(['can:profile.manage_own', 'throttle:auth']);
    Route::middleware('can:doctor.profile.manage_own')->group(function () {
        Route::get('/doctor/profile', [DoctorController::class, 'own']);
        Route::post('/doctor/profile/{action}', [DoctorController::class, 'change'])->whereIn('action', ['edit', 'submit', 'upload']);
    });
    Route::put('/doctor/schedule', [DoctorController::class, 'change'])->defaults('action', 'schedule')->middleware('can:doctor.schedule.manage_own');
    Route::prefix('admin')->middleware('can:doctors.manage')->group(function () {
        Route::get('/doctors', [DoctorController::class, 'index'])->name('admin.doctors');
        Route::post('/doctors', [DoctorAdministrationController::class, 'create'])->name('admin.onboard');
        Route::get('/doctors/{doctor}', [DoctorController::class, 'admin']);
        Route::post('/doctors/{doctor}/{action}', [DoctorController::class, 'change'])->whereIn('action', ['verify', 'reject', 'revoke', 'approve_photo', 'publish', 'unpublish', 'location', 'specializations']);
        Route::get('/doctors/{doctor}/documents/{file}', [DoctorController::class, 'download']);
        Route::get('/reference/{catalog}', [DoctorAdministrationController::class, 'catalog'])->whereIn('catalog', ['rooms', 'specializations'])->name('admin.catalog');
        Route::post('/specializations', [DoctorAdministrationController::class, 'specialization']);
        Route::put('/specializations/{specialization}', [DoctorAdministrationController::class, 'specialization']);
    });
    Route::put('/admin/doctors/{doctor}/schedule', [DoctorController::class, 'change'])->defaults('action', 'schedule')->middleware('can:schedules.manage_any');
    Route::prefix('admin')->middleware('can:users.manage')->group(function () {
        Route::get('/users', [DoctorAdministrationController::class, 'users']);
        Route::post('/users', [DoctorAdministrationController::class, 'create']);
        Route::patch('/users/{user}', [DoctorAdministrationController::class, 'update']);
        Route::get('/patients', [DoctorAdministrationController::class, 'users'])->name('admin.patients');
    });
});
