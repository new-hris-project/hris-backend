<?php

namespace App\Http\Controllers\Hris;

use App\Services\Hris\LegacyModuleAccess;
use App\Services\Hris\MedicalAccess;
use Illuminate\Http\Request;

/**
 * Medical as in the old HRIS app (the user, 10-12-2026): hris-api/medical-ess/{path} runs the old medical routes of routes/api.php
 * (ESSController, ESSTransaksiController, ESSInputController, MedicalDashboardController) for the signed-in HRIS user.
 * The right is the menu button of User Group (MedicalAccess); see LegacyModuleController.
 */
class MedicalEssController extends LegacyModuleController
{
    protected const LABEL = 'Medical';

    protected const CODE = 'MEDICAL';

    /** lookups every Medical menu reads (a claim needs the types and expenses, a limit and a template the room types) */
    protected const LOOKUP = ['GET ess_medical_type', 'GET ess_expense', 'GET ess_kelas_kamar'];

    protected function rights(): LegacyModuleAccess
    {
        return app(MedicalAccess::class);
    }

    /** Medical Request without Medical Process lists only the claims the user created (as api-hris medical_claim_list) */
    protected function prepare(string $name, Request $sub, object $user, LegacyModuleAccess $rights): void
    {
        if ($name === 'GET medical_claim_list' && ! $rights->holds($user, 'hris_web.ess.ess_medical_claim.view')) {
            $sub->query->set('mine', '1');
            $sub->request->set('mine', '1');
        }
    }
}
