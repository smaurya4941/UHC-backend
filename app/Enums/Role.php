<?php

namespace App\Enums;

/**
 * Application roles. A user may hold several roles (e.g. the owner is Doctor + Admin).
 * Stored as strings in `user_roles.role` (see docs/reference/database-schema.md).
 */
enum Role: string
{
    case Patient = 'patient';
    case Doctor = 'doctor';
    case Receptionist = 'receptionist';
    case Admin = 'admin';

    public function label(): string
    {
        return match ($this) {
            self::Patient => 'Patient',
            self::Doctor => 'Doctor',
            self::Receptionist => 'Receptionist',
            self::Admin => 'Administrator',
        };
    }

    /** Higher number = more privileged. Used to pick a default dashboard. */
    public function rank(): int
    {
        return match ($this) {
            self::Patient => 1,
            self::Doctor => 2,
            self::Receptionist => 3,
            self::Admin => 4,
        };
    }

    /**
     * Privileged roles are assigned only by an admin (FR-AUTH-005) and need MFA
     * when config('uhc.mfa.enforce') is on (see config/uhc.php).
     */
    public function isPrivileged(): bool
    {
        return $this !== self::Patient;
    }

    /**
     * Fixed role → permission map (Phase 2 §3.3). A multi-role user gets the union,
     * except that clinical access is never inherited from staff roles (RULE-SEC-02):
     * that is enforced by record Policies, which check "assigned doctor", not permissions.
     *
     * @return list<Permission>
     */
    public function permissions(): array
    {
        $staff = [
            Permission::PatientsSearch,
            Permission::PatientsCreateAssisted,
            Permission::AppointmentsBookForPatient,
            Permission::AppointmentsManage,
            Permission::PaymentsRecord,
        ];

        return match ($this) {
            self::Patient => [
                Permission::ProfileManageOwn,
                Permission::AppointmentsBookSelf,
                Permission::AppointmentsViewOwn,
            ],
            self::Doctor => [
                Permission::ProfileManageOwn,
                Permission::DoctorProfileManageOwn,
                Permission::DoctorScheduleManageOwn,
                Permission::AppointmentsHandleAssigned,
                Permission::ConsultationsConduct,
            ],
            self::Receptionist => [Permission::ProfileManageOwn, ...$staff],
            self::Admin => [
                Permission::ProfileManageOwn,
                ...$staff,
                Permission::PaymentsCorrect,
                Permission::PaymentsViewAll,
                Permission::DoctorsManage,
                Permission::SchedulesManageAny,
                Permission::InventoryManage,
                Permission::RentalsManage,
                Permission::UsersManage,
                Permission::SettingsManage,
                Permission::AuditView,
                Permission::ContactManage,
            ],
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
