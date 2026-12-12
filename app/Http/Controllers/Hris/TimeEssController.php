<?php

namespace App\Http\Controllers\Hris;

use App\Models\Compat\GroupTingkatJabatanModel;
use App\Services\Hris\LegacyModuleAccess;
use App\Services\Hris\TimeEssAccess;
use Illuminate\Http\Request;

/**
 * The ESS setup of Time Management and Leave as in the old HRIS app (the user, 11-12-2026): hris-api/time-ess/{path} runs the old
 * routes of routes/api.php (ESSController, ESSInputController, ESSTransaksiController, HRMasterInputController, MassLeaveController)
 * for the signed-in HRIS user. The right is the menu button of User Group (TimeEssAccess); see LegacyModuleController.
 */
class TimeEssController extends LegacyModuleController
{
    protected const LABEL = 'Time';

    protected const CODE = 'TIME_ESS';

    /** the companies (Attendance Correction Setting, Leave Regulation, Mass Leave), locations, religions (Activity) and job levels */
    protected const LOOKUP = ['GET perusahaan', 'GET agama', 'GET tingkat_jabatan'];

    protected const OPEN = ['GET lokasi'];

    /** the key of the company master (Attendance Correction Setting saves with it) must not edit the company itself (Core HR) */
    protected const DENY = ['PUT perusahaan'];

    protected function rights(): LegacyModuleAccess
    {
        return app(TimeEssAccess::class);
    }

    /** GET hris-api/time-ess-grade-groups: the grade groups (mst_grup_tingkat_jabatan) the rows of a Leave Regulation are for; the old API has no list of them */
    public function gradeGroups(Request $request)
    {
        $this->allow($request, TimeEssAccess::REGULATION, [TimeEssAccess::REGULATION]);

        return $this->ok(GroupTingkatJabatanModel::query()->orderBy('kode')->get(['kode', 'nama'])->map(fn ($g) => ['kode' => (string) $g->kode, 'nama' => (string) $g->nama])->all());
    }
}
