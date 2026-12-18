<?php

namespace App\Services;

use App\Services\Hris\RoleHolders;
use App\Support\AfterResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Mobil Pool (18-12-2026): what the shared business trip code needs. The screens are in MobilPoolController; the requests are
 * made in api-ess (MobilPoolService there has the same trip_approved).
 */
class MobilPoolService
{
    /** a trip was approved: its Mobil Pool requests now wait for Office Management, who are told once */
    public static function trip_approved(string $id_dinas): void
    {
        try {
            $n = DB::connection('ess_transaction')->table('trn_mobil_pool')->where('id_dinas', $id_dinas)->where('status', 'pending')->count();
            if ($n > 0) {
                $om = app(RoleHolders::class)->niks(...RoleHolders::MOBIL_POOL);
                AfterResponse::run(fn () => (new HRISEmailService())->send($om, 'New Mobil Pool request',
                    'Business trip '.$id_dinas.' is approved and has '.$n.' Mobil Pool request(s) waiting for Office Management.', [], ['source' => 'mobil_pool']));
            }
        } catch (Throwable $e) {
            Log::error('Mobil Pool notice failed', ['id_dinas' => $id_dinas, 'error' => $e->getMessage()]);
        }
    }
}
