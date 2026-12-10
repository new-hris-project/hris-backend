<?php

namespace App\Services\Hris;

/**
 * The rights of IDP and Talent Development for a HRIS user (the user, 10-12-2026: both work on the talent_development database, in
 * HRIS and in mobile ESS, as in the old HRIS app; informance is gone). Old menus: Development > IDP, Talent Development.
 * Talent Development of the old HRIS is a summary of the IDPs (read only).
 */
class DevelopmentAccess extends LegacyModuleAccess
{
    public const IDP = '/idp';

    public const TALENT = '/talent_development';

    public const REQUEST = self::IDP;

    public const MENUS = [self::IDP, self::TALENT];

    public const ACTIONS = [
        'hris_web.development.idp.view' => [self::IDP, null],
        'hris_web.development.idp.create' => [self::IDP, 'Add'],
        'hris_web.development.idp.edit' => [self::IDP, 'Edit'],
        'hris_web.development.idp.cancel' => [self::IDP, 'Delete'],
        'hris_web.development.idp.upload_file' => [self::IDP, 'Upload'],
        'hris_web.development.talent_development.view' => [self::TALENT, null],
    ];
}
