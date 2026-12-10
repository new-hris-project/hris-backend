<?php

namespace App\Services\Hris;

/**
 * The rights of the organization structure for a HRIS user (the user, 10-12-2026: the concept of the old HRIS app, slots of
 * hr_master.mst_struktur_organisasi_detail, with the look of the new HRIS). Menus: Organization Structure (view) and SO Setup
 * (draft changes, submit, approval, assign / remove employees).
 */
class OrganizationAccess extends LegacyModuleAccess
{
    public const REQUEST = '/so_setup';

    public const MENUS = ['/organization_structure', self::REQUEST];

    public const ACTIONS = [
        'hris_web.organization.organization_structure.view' => ['/organization_structure', null],
        'hris_web.organization.so_setup.view' => [self::REQUEST, null],
        'hris_web.organization.so_setup.create_position' => [self::REQUEST, 'Add'],
        'hris_web.organization.so_setup.edit_position' => [self::REQUEST, 'Edit'],
        'hris_web.organization.so_setup.assign_employee' => [self::REQUEST, 'Edit'],
        'hris_web.organization.so_setup.remove_employee' => [self::REQUEST, 'Delete'],
        'hris_web.organization.so_setup.submit' => [self::REQUEST, 'Post'],
        'hris_web.organization.so_setup.approve' => [self::REQUEST, 'Approve'],
        'hris_web.organization.so_setup.reject' => [self::REQUEST, 'Approve'],
    ];
}
