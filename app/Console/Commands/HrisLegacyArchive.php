<?php

namespace App\Console\Commands;

use App\Services\Hris\LegacyArchive;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

/** full-api (the user, 11-12-2026): payslips 2018-2025 and NPWP addresses of the old HRIS into HRIS. Only counts are shown. */
class HrisLegacyArchive extends Command
{
    protected $signature = 'hris:legacy-archive
        {--part=all : all, payslips, verify or tax-address}
        {--payroll=payroll_2026 : old payroll database}
        {--master=hr_master_2026 : old master database}
        {--transaksi=hr_transaksi_2026 : old transaction database}
        {--before=2026-01 : payslips of months before this one (YYYY-MM)}
        {--dry : only count, change nothing}';

    protected $description = 'Takes the old payslips (into payslip_archives, read only) and the NPWP addresses into HRIS; the old databases are only read';

    public function handle(LegacyArchive $archive): int
    {
        $part = (string) $this->option('part');
        $dry = (bool) $this->option('dry');
        try {
            if (in_array($part, ['all', 'payslips'], true)) {
                $last = 0;
                $res = $archive->payslips($this->option('payroll'), $this->option('master'), $this->option('transaksi'), $this->option('before'), $dry,
                    function (string $t) use (&$last) {
                        if (time() - $last >= 30) {
                            $this->line("  payslips $t");
                            $last = time();
                        }
                    });
                $this->show('payslips', $res);
            }
            if (in_array($part, ['all', 'verify'], true) && ! $dry) {
                $this->show('verify', $archive->verify($this->option('payroll'), $this->option('before')));
            }
            if (in_array($part, ['all', 'tax-address'], true)) {
                $this->show('NPWP address', $archive->taxAddress($this->option('master'), $dry));
            }
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } catch (Throwable $e) {
            // a database error can contain data, so only its kind and code are shown
            $this->error('Stopped: '.$e::class.' '.$e->getCode().'. Rows saved before stay; run again to go on.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /** @param array<string, int> $res */
    private function show(string $what, array $res): void
    {
        $this->info($what.': '.implode(', ', array_map(fn ($k, $v) => "$k $v", array_keys($res), $res)));
    }
}
