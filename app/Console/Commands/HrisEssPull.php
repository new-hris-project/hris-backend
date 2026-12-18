<?php

namespace App\Console\Commands;

use App\Services\Hris\Bridge\EssAttendancePull;
use App\Services\Hris\Bridge\EssLeavePull;
use App\Services\Hris\Bridge\EssMedicalPull;
use App\Services\Hris\Bridge\EssPermitPull;
use Illuminate\Console\Command;

/** Takes the leave approved in ESS into HRIS (the user, 04-12-2026). Run every 5 minutes by the scheduler when HRIS_ESS=on. */
class HrisEssPull extends Command
{
    protected $signature = 'hris:ess-pull {--limit=200}';

    protected $description = 'Takes the leave, permits, attendance corrections and medical claims approved in ESS into HRIS, and reverses those canceled in ESS';

    public function handle(EssLeavePull $pull, EssPermitPull $permits, EssAttendancePull $attendance, EssMedicalPull $medical): int
    {
        if (! config('hris_ess.enabled')) {
            $this->info('ESS is off (HRIS_ESS). Nothing was done.');

            return self::SUCCESS;
        }
        $errors = 0;
        foreach (['Leave' => $pull, 'Permits' => $permits, 'Attendance corrections' => $attendance, 'Medical claims' => $medical] as $what => $p) {
            // one kind that cannot be read (a table of ESS missing) does not stop the other
            try {
                $r = $p->run((int) $this->option('limit'));
            } catch (\Throwable $e) {
                $errors++;
                $this->error("$what: ".class_basename($e).' '.$e->getCode());

                continue;
            }
            $errors += $r['errors'];
            $this->info("$what taken: {$r['taken']}, reversed: {$r['reversed']}, with a problem: {$r['errors']} (see ess_links, for medical claims the records of /medical_claim_payroll).");
        }

        return $errors ? self::FAILURE : self::SUCCESS;
    }
}
