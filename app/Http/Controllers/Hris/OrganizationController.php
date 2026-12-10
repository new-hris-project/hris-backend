<?php

namespace App\Http\Controllers\Hris;

use App\Services\Hris\LegacyModuleAccess;
use App\Services\Hris\OrganizationAccess;

/**
 * The organization structure as in the old HRIS app (the user, 10-12-2026): hris-api/organization/{path} runs the old routes of
 * SOController (routes/api.php) for the signed-in HRIS user, on the tables the recruitment portal and MSS read
 * (mst_struktur_organisasi_detail, trn_struktur_organisasi). The right is the menu button of User Group (OrganizationAccess).
 */
class OrganizationController extends LegacyModuleController
{
    protected const LABEL = 'Organization structure';

    protected const CODE = 'ORGANIZATION';

    protected function rights(): LegacyModuleAccess
    {
        return app(OrganizationAccess::class);
    }
}
