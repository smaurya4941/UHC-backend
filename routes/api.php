<?php

use App\Http\Controllers\Api\AppointmentController;
use App\Http\Controllers\Api\MeetingLinkController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\PrescriptionController;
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
use App\Http\Controllers\Api\PatientController;
use App\Http\Controllers\Api\Public\PublicClinicController;
use App\Http\Controllers\Api\Public\SiteController;
use App\Http\Controllers\Api\Public\TestimonialController;
use App\Http\Controllers\Api\AdminOverviewController;
use App\Http\Controllers\Api\AuditLogController;
use App\Http\Controllers\Api\SettingsAdminController;
use App\Http\Controllers\Api\TestimonialAdminController;
use App\Http\Controllers\Api\Rentals\ClinicImageController;
use App\Http\Controllers\Api\Rentals\CommitmentController;
use App\Http\Controllers\Api\Rentals\EnquiryController;
use App\Http\Controllers\Api\Rentals\InventoryController;
use App\Http\Controllers\Api\Rentals\TenantController;
use App\Http\Controllers\Api\RescheduleController;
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
Route::middleware('throttle:public-read')->group(function () {
    Route::get('/site-info', SiteController::class)->name('site-info');
    Route::get('/testimonials', [TestimonialController::class, 'index']);
    // Searches that run real queries also get the stricter public-search limit (Phase 10.4).
    Route::get('/doctors', [DoctorController::class, 'index'])->middleware('throttle:public-search');
    Route::get('/doctors/next-slots', [DoctorController::class, 'nextSlots'])->middleware('throttle:public-search');
    Route::get('/doctors/{slug}', [DoctorController::class, 'show']);
    Route::get('/doctors/{slug}/photo', [DoctorController::class, 'photo']);
    Route::get('/doctors/{slug}/slots', [DoctorController::class, 'slots'])->middleware('throttle:public-search');
    Route::get('/doctors/{slug}/availability', [DoctorController::class, 'availability'])->middleware('throttle:public-search');
    // Phase 9: Rent a Clinic (public). Only published, active clinics are visible; no login needed.
    Route::get('/clinics', [PublicClinicController::class, 'index'])->middleware('throttle:public-search');
    Route::get('/clinics/{slug}', [PublicClinicController::class, 'show']);
    Route::get('/clinics/{slug}/images/{image}', [PublicClinicController::class, 'image'])->whereNumber('image');
    Route::get('/facilities', [PublicClinicController::class, 'facilities']);
    Route::get('/{catalog}', [DoctorAdministrationController::class, 'catalog'])->whereIn('catalog', ['languages', 'specializations']);
});
Route::post('/rental-enquiries', [PublicClinicController::class, 'enquire'])->middleware('throttle:rental-enquiry')->name('rental-enquiries.store');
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
Route::middleware(['auth:sanctum', 'active', 'throttle:api'])->prefix('auth')->name('auth.')->group(function () {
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
Route::middleware(['auth:sanctum', 'active', 'mfa', 'throttle:api', 'cache.headers:private;no_store'])->group(function () {
    Route::put('/auth/email', ChangeEmailController::class)->middleware(['can:profile.manage_own', 'throttle:auth']);
    Route::middleware('can:doctor.profile.manage_own')->group(function () {
        Route::get('/doctor/profile', [DoctorController::class, 'own']);
        Route::post('/doctor/profile/{action}', [DoctorController::class, 'change'])->whereIn('action', ['edit', 'submit', 'upload'])->middleware('throttle:20,1');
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

    // ------------------------------------------------------------ Phase 7: appointments
    // Who may see or change a given appointment is decided by AppointmentPolicy (404 when not visible).
    // Every mutation needs an Idempotency-Key header (428 IDEMPOTENCY_KEY_REQUIRED without one).
    Route::get('/appointments', [AppointmentController::class, 'index']);
    Route::post('/appointments', [AppointmentController::class, 'store'])->middleware('throttle:booking');
    Route::get('/appointments/{reference}', [AppointmentController::class, 'show']);
    Route::get('/appointments/{reference}/history', [AppointmentController::class, 'history']);
    Route::post('/appointments/{reference}/{action}', [AppointmentController::class, 'act'])
        ->whereIn('action', ['confirm', 'reject', 'cancel', 'check-in', 'start', 'complete', 'no-show']);
    Route::get('/appointments/{reference}/reschedules', [RescheduleController::class, 'forAppointment']);
    Route::post('/appointments/{reference}/reschedules', [RescheduleController::class, 'store'])->middleware('throttle:booking');
    Route::get('/reschedules', [RescheduleController::class, 'index']);
    Route::post('/reschedules/{id}/{action}', [RescheduleController::class, 'act'])->whereNumber('id')->whereIn('action', ['approve', 'reject', 'withdraw']);

    // ------------------------------------------------------------ Phase 8: consultation completion
    // Meeting link: the assigned doctor writes; patient and doctor read (patient only inside the join window); staff see a flag.
    Route::get('/appointments/{reference}/meeting-link', [MeetingLinkController::class, 'show']);
    Route::put('/appointments/{reference}/meeting-link', [MeetingLinkController::class, 'update']);
    Route::post('/appointments/{reference}/meeting-link/extend', [MeetingLinkController::class, 'extend']);
    // Prescriptions: clinical, patient + assigned doctor only.
    Route::get('/appointments/{reference}/prescriptions', [PrescriptionController::class, 'index']);
    Route::post('/appointments/{reference}/prescriptions', [PrescriptionController::class, 'store'])->middleware('throttle:20,1');
    Route::get('/prescriptions', [PrescriptionController::class, 'mine'])->middleware('can:appointments.view_own');
    Route::get('/prescriptions/{id}/download', [PrescriptionController::class, 'download'])->whereNumber('id')->middleware('throttle:60,1');
    // Manual payments (Idempotency-Key required on every POST).
    Route::get('/appointments/{reference}/payments', [PaymentController::class, 'index']);
    Route::post('/appointments/{reference}/payments', [PaymentController::class, 'store'])->middleware(['can:payments.record', 'throttle:30,1']);
    Route::post('/payments/{id}/reverse', [PaymentController::class, 'reverse'])->whereNumber('id')->middleware(['can:payments.correct', 'throttle:10,1']);
    Route::post('/payments/{id}/refund', [PaymentController::class, 'refund'])->whereNumber('id')->middleware(['can:payments.correct', 'throttle:10,1']);
    // In-app notifications of the signed-in user.
    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::post('/notifications/read-all', [NotificationController::class, 'readAll']);
    Route::post('/notifications/{id}/read', [NotificationController::class, 'read'])->whereUuid('id');

    // Reception: patient lookup and assisted (no-login) records.
    Route::get('/patients', [PatientController::class, 'index'])->middleware('can:patients.search');
    Route::post('/patients', [PatientController::class, 'store'])->middleware('can:patients.create_assisted');
});

// ---------------------------------------------------------------- Phase 9: Rent a Clinic (admin)
// inventory.manage: buildings, floors, clinics, facilities, photos, maintenance. rentals.manage: leads, tenants, holds, tenancies.
// Both are admin-only (receptionists have no rental access). Bad ids are 404 via whereNumber / model binding.
Route::middleware(['auth:sanctum', 'active', 'mfa', 'throttle:api', 'cache.headers:private;no_store'])->prefix('admin')->group(function () {
    Route::middleware('can:inventory.manage')->group(function () {
        Route::get('/buildings', [InventoryController::class, 'buildings']);
        Route::post('/buildings', [InventoryController::class, 'storeBuilding']);
        Route::patch('/buildings/{building}', [InventoryController::class, 'updateBuilding'])->whereNumber('building');
        Route::get('/floors', [InventoryController::class, 'floors']);
        Route::post('/floors', [InventoryController::class, 'storeFloor']);
        Route::patch('/floors/{floor}', [InventoryController::class, 'updateFloor'])->whereNumber('floor');
        Route::get('/facilities', [InventoryController::class, 'facilities']);
        Route::post('/facilities', [InventoryController::class, 'storeFacility']);
        Route::patch('/facilities/{facility}', [InventoryController::class, 'updateFacility'])->whereNumber('facility');

        Route::get('/clinics', [InventoryController::class, 'clinics']);
        Route::get('/clinics/occupancy', [InventoryController::class, 'occupancy']);
        Route::post('/clinics', [InventoryController::class, 'storeClinic']);
        Route::get('/clinics/{clinic}', [InventoryController::class, 'showClinic'])->whereNumber('clinic');
        Route::patch('/clinics/{clinic}', [InventoryController::class, 'updateClinic'])->whereNumber('clinic');
        Route::post('/clinics/{clinic}/status', [InventoryController::class, 'status'])->whereNumber('clinic');
        Route::post('/clinics/{clinic}/publish', [InventoryController::class, 'publish'])->whereNumber('clinic');
        Route::post('/clinics/{clinic}/unpublish', [InventoryController::class, 'unpublish'])->whereNumber('clinic');
        Route::put('/clinics/{clinic}/facilities', [InventoryController::class, 'syncFacilities'])->whereNumber('clinic');
        Route::put('/clinics/{clinic}/specialties', [InventoryController::class, 'syncSpecialties'])->whereNumber('clinic');
        Route::put('/clinics/{clinic}/pricing', [InventoryController::class, 'pricing'])->whereNumber('clinic');
        Route::get('/clinics/{clinic}/blocks', [InventoryController::class, 'blocks'])->whereNumber('clinic');
        Route::post('/clinics/{clinic}/blocks', [InventoryController::class, 'storeBlock'])->whereNumber('clinic');
        Route::get('/clinics/{clinic}/availability', [InventoryController::class, 'availability'])->whereNumber('clinic');
        Route::post('/clinic-blocks/{block}/release', [InventoryController::class, 'releaseBlock'])->whereNumber('block');
        Route::post('/clinics/{clinic}/images', [ClinicImageController::class, 'store'])->whereNumber('clinic')->middleware('throttle:20,1');
        Route::patch('/clinic-images/{image}', [ClinicImageController::class, 'update'])->whereNumber('image');
        Route::delete('/clinic-images/{image}', [ClinicImageController::class, 'destroy'])->whereNumber('image');
        Route::get('/clinic-images/{image}/file', [ClinicImageController::class, 'file'])->whereNumber('image');
    });

    Route::middleware('can:rentals.manage')->group(function () {
        Route::get('/enquiries', [EnquiryController::class, 'index']);
        Route::get('/enquiries/{enquiry:id}', [EnquiryController::class, 'show'])->whereNumber('enquiry');
        Route::post('/enquiries/{enquiry:id}/transition', [EnquiryController::class, 'transition'])->whereNumber('enquiry');
        Route::post('/enquiries/{enquiry:id}/notes', [EnquiryController::class, 'note'])->whereNumber('enquiry');
        Route::patch('/enquiries/{enquiry:id}/follow-up', [EnquiryController::class, 'followUp'])->whereNumber('enquiry');
        Route::post('/enquiries/{enquiry:id}/visits', [EnquiryController::class, 'scheduleVisit'])->whereNumber('enquiry');
        Route::get('/visits', [EnquiryController::class, 'visits']);
        Route::get('/visits/{visit}', [EnquiryController::class, 'showVisit'])->whereNumber('visit');
        Route::post('/visits/{visit}/transition', [EnquiryController::class, 'transitionVisit'])->whereNumber('visit');

        Route::get('/tenants', [TenantController::class, 'index']);
        Route::post('/tenants', [TenantController::class, 'store']);
        Route::get('/tenants/{tenant}', [TenantController::class, 'show'])->whereNumber('tenant');
        Route::patch('/tenants/{tenant}', [TenantController::class, 'update'])->whereNumber('tenant');
        Route::post('/tenants/{tenant}/verify', [TenantController::class, 'verify'])->whereNumber('tenant');
        Route::post('/tenants/{tenant}/link-user', [TenantController::class, 'linkUser'])->whereNumber('tenant');

        Route::get('/reservations', [CommitmentController::class, 'reservationIndex']);
        Route::post('/reservations', [CommitmentController::class, 'reservationStore'])->middleware('throttle:booking');
        Route::get('/reservations/{reservation}', [CommitmentController::class, 'reservationShow'])->whereNumber('reservation');
        Route::post('/reservations/{reservation}/release', [CommitmentController::class, 'reservationRelease'])->whereNumber('reservation');
        Route::get('/allocations', [CommitmentController::class, 'allocationIndex']);
        Route::post('/allocations', [CommitmentController::class, 'allocationStore'])->middleware('throttle:booking');
        Route::get('/allocations/{allocation}', [CommitmentController::class, 'allocationShow'])->whereNumber('allocation');
        Route::post('/allocations/{allocation}/amend', [CommitmentController::class, 'allocationAmend'])->whereNumber('allocation');
        Route::post('/allocations/{allocation}/cancel', [CommitmentController::class, 'allocationCancel'])->whereNumber('allocation');
        Route::post('/allocations/{allocation}/terminate', [CommitmentController::class, 'allocationTerminate'])->whereNumber('allocation');
    });

    Route::get('/overview', AdminOverviewController::class)->middleware('can:doctors.manage');
    Route::middleware('can:settings.manage')->prefix('settings')->group(function () {
        Route::get('/', [SettingsAdminController::class, 'index']);
        Route::patch('/', [SettingsAdminController::class, 'update']);
    });
    Route::middleware('can:audit.view')->prefix('audit-logs')->group(function () {
        Route::get('/', [AuditLogController::class, 'index']);
        Route::get('/facets', [AuditLogController::class, 'facets']);
    });
    Route::middleware('can:settings.manage')->prefix('testimonials')->group(function () {
        Route::get('/', [TestimonialAdminController::class, 'index']);
        Route::post('/', [TestimonialAdminController::class, 'store']);
        Route::patch('/{testimonial}', [TestimonialAdminController::class, 'update'])->whereNumber('testimonial');
        Route::delete('/{testimonial}', [TestimonialAdminController::class, 'destroy'])->whereNumber('testimonial');
    });
});
