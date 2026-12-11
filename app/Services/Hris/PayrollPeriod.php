<?php

namespace App\Services\Hris;

use Illuminate\Support\Facades\DB;

/**
 * The payroll period that is open now (UAT notes 11-12-2026): the month after the last closed salary payroll. A payroll is
 * closed when it is Posted or Paid; a month whose salary payroll is generated but not posted yet stays the open month.
 * "Payroll November is closed, so we are in December": a loan, termination, new employee or PCN may not start before
 * December any more (each module says which date it checks).
 */
class PayrollPeriod
{
    private ?string $open = null;

    private bool $read = false;

    /** the open month (YYYY-MM), or null when HRIS has no closed salary payroll yet */
    public function open(): ?string
    {
        if (! $this->read) {
            $this->read = true;
            $db = DB::connection('hris');
            $closed = $db->table('payroll_runs')->where('type', 'Salary')->whereIn('status', ['Posted', 'Paid'])->max('period');
            $this->open = $closed === null ? null : date('Y-m', strtotime($closed.'-01 +1 month'));
        }

        return $this->open;
    }

    /** the last closed month (YYYY-MM), or null */
    public function closed(): ?string
    {
        $o = $this->open();

        return $o === null ? null : date('Y-m', strtotime($o.'-01 -1 month'));
    }

    /** the last day of the last closed month (Y-m-d), or null */
    public function lastClosedDay(): ?string
    {
        $c = $this->closed();

        return $c === null ? null : date('Y-m-t', strtotime($c.'-01'));
    }

    /** "Payroll 2026-11 is closed: …" when the month of $date is before the open month, else null */
    public function beforeOpen(?string $date, string $what): ?string
    {
        $open = $this->open();
        if ($open === null || ! is_string($date) || ! preg_match('/^\d{4}-\d\d/', $date) || substr($date, 0, 7) >= $open) {
            return null;
        }

        return 'Payroll '.$this->closed().' is closed. '.$what.' must be in '.$open.' or later.';
    }

    /** "… can be posted from …" when the month of $date is after the open month (posting waits until that payroll month) */
    public function afterOpen(?string $date, string $what): ?string
    {
        $open = $this->open();
        if ($open === null || ! is_string($date) || ! preg_match('/^\d{4}-\d\d/', $date) || substr($date, 0, 7) <= $open) {
            return null;
        }

        return $what.' is in '.substr($date, 0, 7).'. It can be posted when payroll '.substr($date, 0, 7).' is the open payroll (now '.$open.').';
    }
}
