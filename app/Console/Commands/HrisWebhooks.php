<?php

namespace App\Console\Commands;

use App\Services\Hris\Api\Webhooks;
use Illuminate\Console\Command;

/** Finds the API v1 events and sends the due webhooks (every minute when HRIS_WEBHOOKS=on). Only counts are shown. */
class HrisWebhooks extends Command
{
    protected $signature = 'hris:webhooks {--scan : only find events} {--send : only send}';

    protected $description = 'Finds the API v1 events (employee, master, payslip) and sends the webhooks that are due';

    public function handle(Webhooks $hooks): int
    {
        if (! config('hris_api.webhooks')) {
            $this->info('Webhooks are off (HRIS_WEBHOOKS). Nothing was done.');

            return self::SUCCESS;
        }
        $both = ! $this->option('scan') && ! $this->option('send');
        if ($both || $this->option('scan')) {
            $r = $hooks->scan();
            $this->info('events: '.implode(', ', array_map(fn ($k, $v) => "$k $v", array_keys($r), $r)));
        }
        if ($both || $this->option('send')) {
            $r = $hooks->send();
            $this->info('deliveries: '.implode(', ', array_map(fn ($k, $v) => "$k $v", array_keys($r), $r)));
        }

        return self::SUCCESS;
    }
}
