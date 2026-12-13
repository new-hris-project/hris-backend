<?php

namespace App\Services\Hris\Payroll;

use App\Http\Controllers\Hris\HrisStop;
use Illuminate\Support\Facades\DB;

/**
 * Last SPT (UAT 11-12-2026): the income and tax of an earlier employer count from the month of the SPT process date. A month
 * whose salary is already processed (or a later month of that year) cannot get it any more: its tax would not include it.
 */
class LastSptCheck
{
    public const COLLECTION = '/employee_last_spt';

    /** @param bool $active Add and Edit: the employee must be active (UAT 13-12-2026); Approve, Unapprove and Cancel do not check it */
    public static function check(string $collection, ?int $employeeId, array $data, bool $active = false): void
    {
        if ($active && $collection === self::COLLECTION && $employeeId !== null) {
            self::active($employeeId, (string) ($data['spt_process_date'] ?? ''));
        }
        $date = (string) ($data['spt_process_date'] ?? '');
        if ($collection !== self::COLLECTION || $employeeId === null || ! preg_match('/^\d{4}-\d{2}/', $date)) {
            return;
        }
        $month = substr($date, 0, 7);
        $last = DB::connection('hris')->table('payroll_results as r')->join('payroll_runs as p', 'p.id', '=', 'r.run_id')->where('r.employee_id', $employeeId)
            ->where('p.type', 'Salary')->where('r.status', '<>', 'Replaced')->where('p.period', '>=', $month)->where('p.period', '<=', substr($date, 0, 4).'-12')->max('p.period');
        if ($last !== null) {
            [$y, $m] = array_map('intval', explode('-', (string) $last));
            $next = $m === 12 ? null : sprintf('%d-%02d', $y, $m + 1);
            throw new HrisStop(422, 'SPT_MONTH', "The salary of $last is already processed for this employee, so the Last SPT cannot start in "
                .$month.'. '.($next ? "Use an SPT Process Date in $next or later." : 'The salary of this year is processed up to December.'));
        }
    }

    /**
     * UAT 13-12-2026: a resigned employee gets no Last SPT. Refused when the resign date (not before the join date: a rehire
     * keeps an old one) is before today or before the SPT Process Date.
     */
    private static function active(int $employeeId, string $date): void
    {
        $e = DB::connection('hris')->table('employees')->where('id', $employeeId)->first(['join_date', 'resign_date']);
        if ($e === null || $e->resign_date === null || (string) $e->resign_date < (string) $e->join_date) {
            return;
        }
        $limit = max(\App\Services\Hris\HrisTime::today(), preg_match('/^\d{4}-\d{2}-\d{2}/', $date) ? substr($date, 0, 10) : '');
        if ((string) $e->resign_date < $limit) {
            throw new HrisStop(422, 'RESIGNED', 'This employee resigned on '.$e->resign_date.'. A Last SPT is only for active employees.');
        }
    }
}
