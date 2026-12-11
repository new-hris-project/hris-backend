<?php

namespace App\Services\Hris;

/**
 * The rights of IDP and Talent Development for a HRIS user (the user, 10-12-2026: both work on the talent_development database, in
 * HRIS and in mobile ESS, as in the old HRIS app; informance is gone). Old menus: Development > IDP, Talent Development.
 * IDP (trn_idp*) and Talent Development (trn_talent_development*) are two features (the user, 10-12-2026): Talent Development is made in
 * HRIS as the old Talent Acquisition app did (TalentDevelopmentController), its progress in mobile ESS. People Development Review
 * (trn_pdr, PdrController) is filled in HRIS too (11-12-2026): mobile ESS and the Facecard read it.
 */
class DevelopmentAccess extends LegacyModuleAccess
{
    public const IDP = '/idp';

    public const TALENT = '/talent_development';

    public const PDR = '/pdr_result';

    public const REQUEST = self::IDP;

    public const MENUS = [self::IDP, self::TALENT, self::PDR];

    public const ACTIONS = [
        'hris_web.development.idp.view' => [self::IDP, null],
        'hris_web.development.idp.create' => [self::IDP, 'Add'],
        'hris_web.development.idp.edit' => [self::IDP, 'Edit'],
        'hris_web.development.idp.cancel' => [self::IDP, 'Delete'],
        'hris_web.development.idp.upload_file' => [self::IDP, 'Upload'],
        'hris_web.development.talent_development.view' => [self::TALENT, null],
        'hris_web.development.talent_development.create' => [self::TALENT, 'Add'],
        'hris_web.development.talent_development.edit' => [self::TALENT, 'Edit'],
        'hris_web.development.talent_development.cancel' => [self::TALENT, 'Delete'],
        'hris_web.development.pdr_result.view' => [self::PDR, null],
        'hris_web.development.pdr_result.create' => [self::PDR, 'Add'],
        'hris_web.development.pdr_result.edit' => [self::PDR, 'Edit'],
        'hris_web.development.pdr_result.delete' => [self::PDR, 'Delete'],
    ];
}
