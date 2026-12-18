<?php

namespace App\Console\Commands;

use App\Services\Hris\Bridge\PullFromEss;
use Illuminate\Console\Command;

/**
 * Takes the leave approved in ESS into HRIS (the user, 04-12-2026). With --auto (the HRIS server runs it every minute, tracker
 * U-20 18-12-2026) it only runs when the interval of Schedule Leave & Absence (default 15 minutes, 0 = off) has passed.
 */
class HrisEssPull extends Command
{
    protected $signature = 'hris:ess-pull {--limit=200} {--auto : only when the interval set in HRIS has passed}';

    protected $description = 'Takes the leave, permits, attendance corrections and medical claims approved in ESS into HRIS, and reverses those canceled in ESS';

    public function handle(PullFromEss $pull): int
    {
        if ($this->option('auto') && config('hris_ess.enabled') && ! $pull->due()) {
            return self::SUCCESS;
        }
        $r = $pull->run($this->option('auto') ? 'Automatic' : 'Command', null, (int) $this->option('limit'));
        if (! $r['ran']) {
            $this->info($r['message']);

            return self::SUCCESS;
        }
        foreach ($r['kinds'] as $what => $k) {
            isset($k['failed'])
                ? $this->error("$what: {$k['failed']}")
                : $this->info("$what taken: {$k['taken']}, reversed: {$k['reversed']}, with a problem: {$k['errors']} (see ess_links, for medical claims the records of /medical_claim_payroll).");
        }

        return $r['errors'] ? self::FAILURE : self::SUCCESS;
    }
}
