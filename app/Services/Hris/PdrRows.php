<?php

namespace App\Services\Hris;

use App\Models\TrnPdrModel;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The People Development Review of employees for the Facecard of HRIS and of mobile ESS (the user, 11-12-2026): the PDR is kept
 * in talent_development.trn_pdr (PdrController, menu People Development Review), as the old apps read it; it is no HRIS module
 * any more. A database that cannot be read gives no PDR, not an error (the rest of the Facecard still shows).
 */
class PdrRows
{
    /** @param string[] $niks @return array<int, array{id:int, nik:string, year:int, predikat:string, saran:string}> newest year first */
    public function of(array $niks): array
    {
        $niks = array_values(array_unique(array_filter(array_map('strval', $niks))));
        if ($niks === []) {
            return [];
        }
        try {
            return TrnPdrModel::whereIn('nik_staff', $niks)->orderBy('nik_staff')->orderByDesc('year')->get(['id', 'nik_staff', 'year', 'predikat', 'saran'])
                ->map(fn ($p) => ['id' => (int) $p->id, 'nik' => (string) $p->nik_staff, 'year' => (int) $p->year,
                    'predikat' => (string) $p->predikat, 'saran' => (string) $p->saran])->all();
        } catch (Throwable $e) {
            Log::warning('PDR could not be read: '.$e->getMessage());

            return [];
        }
    }
}
