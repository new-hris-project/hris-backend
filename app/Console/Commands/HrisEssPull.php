<?php

namespace App\Console\Commands;

use App\Services\Hris\Bridge\EssPullRunner;
use Illuminate\Console\Command;

/**
 * Takes the leave approved in ESS into HRIS (the user, 04-12-2026). Run every 5 minutes by the scheduler when HRIS_ESS=on.
 * The pulls run through EssPullRunner (18-12-2026), shared with the "Take from ESS" button: a run that finds the button busy does nothing.
 */
class HrisEssPull extends Command
{
    protected $signature = 'hris:ess-pull {--limit=200}';

    protected $description = 'Takes the leave, permits, attendance corrections and medical claims approved in ESS into HRIS, and reverses those canceled in ESS';

    public function handle(EssPullRunner $runner): int
    {
        if (! config('hris_ess.enabled')) {
            $this->info('ESS is off (HRIS_ESS). Nothing was done.');

            return self::SUCCESS;
        }
        $result = $runner->run((int) $this->option('limit'));
        if ($result === null) {
            $this->info('ESS is being taken right now (the Take from ESS button). Nothing was done.');

            return self::SUCCESS;
        }
        $errors = 0;
        foreach (EssPullRunner::KINDS as $kind => $what) {
            $r = $result[$kind];
            $errors += $r['errors'];
            // one kind that cannot be read (a table of ESS missing) does not stop the other
            if (isset($r['failed'])) {
                $this->error("$what: ".$r['failed']);

                continue;
            }
            $this->info("$what taken: {$r['taken']}, reversed: {$r['reversed']}, with a problem: {$r['errors']} (see ess_links, for medical claims the records of /medical_claim_payroll).");
        }

        return $errors ? self::FAILURE : self::SUCCESS;
    }
}
