<?php

namespace App\Enums;

/**
 * Coarse capabilities, fixed in code (decision D-16). Each one is registered as a Laravel
 * Gate with the same name, so routes can use ->middleware('can:settings.manage') and code
 * can use Gate::allows(Permission::SettingsManage->value).
 *
 * A permission answers "may this ROLE ever do this kind of thing?". Whether the user may do
 * it to THIS record in THIS state (own appointment, assigned doctor, cutoff...) is decided by
 * Policies in the module phases (Phase 2 §3.2 steps 2 and 3).
 *
 * References in comments are Phase 2 permission-matrix rows (P-xx).
 */
enum Permission: string
{
    // Every signed-in user
    case ProfileManageOwn = 'profile.manage_own';                    // P-41

    // Patient
    case AppointmentsBookSelf = 'appointments.book_self';            // P-05 (verified email + adult + active)
    case AppointmentsViewOwn = 'appointments.view_own';              // P-10, P-12..P-14, P-22, P-24, P-25

    // Doctor (record scope: own profile / assigned appointments)
    case DoctorProfileManageOwn = 'doctor.profile.manage_own';       // P-29
    case DoctorScheduleManageOwn = 'doctor.schedule.manage_own';     // P-16
    case AppointmentsHandleAssigned = 'appointments.handle_assigned'; // P-10..P-13, P-15, P-17
    case ConsultationsConduct = 'consultations.conduct';             // P-18..P-21, P-23

    // Reception + admin (operational, never clinical content: RULE-SEC-02)
    case PatientsSearch = 'patients.search';                         // P-09
    case PatientsCreateAssisted = 'patients.create_assisted';        // P-08
    case AppointmentsBookForPatient = 'appointments.book_for_patient'; // P-06, P-07
    case AppointmentsManage = 'appointments.manage';                 // P-10..P-13, P-15, P-17, P-20
    case PaymentsRecord = 'payments.record';                         // P-26

    // Admin only
    case PaymentsCorrect = 'payments.correct';                       // P-27, P-28
    case PaymentsViewAll = 'payments.view_all';                      // every payment + Razorpay orders (22 Dec 2026)
    case DoctorsManage = 'doctors.manage';                           // P-30..P-33
    case SchedulesManageAny = 'schedules.manage_any';                // P-16 (admin on behalf, audited)
    case InventoryManage = 'inventory.manage';                       // P-34
    case RentalsManage = 'rentals.manage';                           // P-35, P-36
    case UsersManage = 'users.manage';                               // P-37, P-38
    case SettingsManage = 'settings.manage';                         // P-39
    case AuditView = 'audit.view';                                   // P-40
    case ContactManage = 'contact.manage';                           // contact-us messages (21 Dec 2026)

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
