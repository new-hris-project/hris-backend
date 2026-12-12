<?php

namespace App\Console\Commands;

use App\Services\Hris\AuditService;
use App\Services\Hris\LegacyFullMerge;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class HrisFullMerge extends Command
{
    protected $signature = 'hris:full-merge {--dry : count what would be added, save nothing}';

    protected $description = 'Adds to the database of 3388 the employees and history of the full migration (hris_full_api) that it does not have yet; changes and removes nothing. Only counts are shown';

    public function handle(LegacyFullMerge $merge, AuditService $audit): int
    {
        try {
            $out = $merge->run(fn (string $t) => $this->line($t), (bool) $this->option('dry'));
        } catch (RuntimeException $e) {
            // a database error can contain data, so only its kind is shown
            $this->error($e::class === RuntimeException::class ? $e->getMessage() : 'Nothing was saved ('.$e::class.' '.$e->getCode().').');

            return self::FAILURE;
        }
        ksort($out);
        foreach ($out as $what => $n) {
            $this->line("$what: $n");
        }
        if (! $this->option('dry')) {
            // the audit row has its own transaction on the connection of the app (the merge ran on the owner connection)
            DB::connection('hris')->transaction(fn () => $audit->add(['action' => 'Add', 'route' => '/personal_data_center', 'record' => 'Full migration', 'user_code' => 'system',
                'detail' => 'hris:full-merge (the user, 12-12-2026: every employee and every year of the backup of 02-12-2026): '
                    .implode(' | ', array_map(fn ($k, $v) => "$k $v", array_keys($out), $out))], null));
        }

        return self::SUCCESS;
    }
}
