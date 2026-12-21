<?php

// ARCHIVED rental workflow (Phase 9): enquiry workflow, visits, tenants, holds, tenancies.
// Loaded from routes/api.php only when config('uhc.rentals_full') (env UHC_RENTALS_FULL) is true.
// This file is required inside the `admin` route group, so the prefix and auth middleware apply.

use App\Http\Controllers\Api\Rentals\CommitmentController;
use App\Http\Controllers\Api\Rentals\EnquiryController;
use App\Http\Controllers\Api\Rentals\TenantController;
use Illuminate\Support\Facades\Route;

Route::middleware('can:rentals.manage')->group(function () {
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
