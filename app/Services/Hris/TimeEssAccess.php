<?php

namespace App\Services\Hris;

/**
 * The rights of the ESS setup of Time Management and Leave for a HRIS user (the user, 11-12-2026). The mobile app reads these
 * ESS tables, so HRIS manages them as the old HRIS app did (ESS > Attendance, ESS > Leave): Shift Setting, Shift Detail,
 * Activity, Attendance Correction Setting, Mass Leave (cuti bersama) and the Leave Regulation (trn_batas_plafon_cuti, the
 * entitlement per company, grade group and years of service that Annual Leave Posting uses).
 */
class TimeEssAccess extends LegacyModuleAccess
{
    public const CORRECTION = '/ess_attendance_correction_setting';

    public const REGULATION = '/leave_regulation';

    public const MASS_LEAVE = '/ess_mass_leave';

    public const MASTERS = [
        'ess_shift' => '/ess_shift', 'ess_shift_detail' => '/ess_shift_detail', 'ess_activity' => '/ess_activity',
        'ess_mass_leave' => self::MASS_LEAVE, 'leave_regulation' => self::REGULATION,
    ];

    public const MENUS = [self::CORRECTION];

    public const REQUEST = self::CORRECTION;

    public const ACTIONS = [
        // the old app saves the two numbers of a company with the key of the company master
        'hris_web.hr_setup.perusahaan.edit' => [self::CORRECTION, 'Edit'],
    ];
}
