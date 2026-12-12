<?php

namespace App\Console\Commands;

use App\Services\Hris\Transactions\PcnDue;
use Illuminate\Console\Command;

/** Scheduled PCNs whose effective date has come change the employee (also done on the first request of each day). */
class HrisPcnApplyDue extends Command
{
    protected $signature = 'hris:pcn-apply-due';

    protected $description = 'Apply the posted PCNs that waited for their effective date';

    public function handle(PcnDue $due): int
    {
        $r = $due->apply();
        $this->info($r['applied'].' scheduled PCN(s) applied.');
        foreach ($r['failed'] as $id => $why) {
            $this->warn("PCN #$id not applied: $why");
        }

        return $r['failed'] ? self::FAILURE : self::SUCCESS;
    }
}
