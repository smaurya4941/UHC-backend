<?php

namespace App\Policies;

use App\Models\DoctorProfile;
use App\Models\User;

class DoctorProfilePolicy
{
    public function publicationBlock(DoctorProfile $d): ?string
    {
        // With the simplified onboarding the admin creates the account with a password, so no email confirmation is needed.
        $emailOk = ! config('uhc.doctor_verification') || $d->user->hasVerifiedEmail();
        if (! $d->user->isActive() || ! $emailOk || ! $d->user->hasRole('doctor')) {
            return 'ACCOUNT_INELIGIBLE';
        }
        $strict = config('uhc.doctor_verification');
        if ($strict && $d->verification_status->value !== 'verified') {
            return 'DOCTOR_NOT_VERIFIED';
        }
        if (($strict && ! $d->photo_approved) || ! $d->photo_key || ! $d->biography || ! $d->specializations()->where('active', true)->exists()) {
            return 'PROFILE_INCOMPLETE';
        }
        if (! $d->services()->where('enabled', true)->exists()) {
            return 'SERVICE_REQUIRED';
        }
        if ($d->services()->where(['enabled' => true, 'mode' => 'in_clinic'])->exists() && ! $d->room?->active) {
            return 'LOCATION_REQUIRED';
        }

        return $d->weekly()->exists() ? null : 'AVAILABILITY_REQUIRED';
    }

    public function block(User $actor, DoctorProfile $d, string $action): ?string
    {
        $own = $actor->id === $d->user_id && $actor->hasRole('doctor');
        // Simplified onboarding: the review actions and the submit step do not exist.
        if (! config('uhc.doctor_verification') && in_array($action, ['submit', 'verify', 'reject', 'revoke', 'approve_photo'], true)) {
            return 'FORBIDDEN';
        }
        if ($action === 'schedule') {
            return $own || $actor->isAdmin() ? null : 'FORBIDDEN';
        }
        if (in_array($action, ['edit', 'submit', 'upload'], true)) {
            // The admin maintains the doctor's profile (details, fees, photo) on the doctor's behalf; only the
            // doctor can submit their own credentials for review (full verification workflow only).
            if (! $own && ! ($actor->isAdmin() && $action !== 'submit')) {
                return 'FORBIDDEN';
            }
            if (config('uhc.doctor_verification') && $d->verification_status->value === 'pending_review') {
                return 'UNDER_REVIEW';
            }
            if ($action === 'submit' && ! in_array($d->verification_status->value, ['draft', 'rejected', 'revoked'])) {
                return 'INVALID_TRANSITION';
            }

            return null;
        }
        if (! $actor->isAdmin()) {
            return 'FORBIDDEN';
        }
        if (in_array($action, ['approve_photo', 'verify', 'reject', 'revoke', 'publish', 'download']) && $actor->id === $d->user_id) {
            return 'SELF_REVIEW';
        }

        return match ($action) {
            'verify','reject' => $d->verification_status->value === 'pending_review' ? null : 'INVALID_TRANSITION',
            'revoke' => $d->verification_status->value === 'verified' ? null : 'INVALID_TRANSITION',
            'publish' => $d->published_at ? 'ALREADY_PUBLISHED' : $this->publicationBlock($d),
            'unpublish' => $d->published_at ? null : 'NOT_PUBLISHED',
            'approve_photo' => $d->photo_key && ! $d->photo_approved ? null : 'NO_PENDING_PHOTO',
            'location','download','specializations' => null,
            default => 'FORBIDDEN',
        };
    }
}
