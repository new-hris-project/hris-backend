<?php

namespace App\Services\Hris;

use Illuminate\Support\Facades\DB;

/**
 * Posted payroll of an employee. Data that a posted payroll used cannot be changed or unposted.
 * Months from before HRIS count too.
 */
class PayrollLock
{
    /** @return string[] the posted months (YYYY-MM) from $from to $to; without $to: from $from on */
    public function posted(int $employeeId, string $from, ?string $to = null): array
    {
        return DB::connection('hris')->table('payroll_results as r')->join('payroll_runs as p', 'p.id', '=', 'r.run_id')->where('r.employee_id', $employeeId)
            ->where('p.type', 'Salary')->where('r.status', 'Posted')->where('p.period', '>=', $from)->when($to !== null, fn ($q) => $q->where('p.period', '<=', $to))
            ->orderBy('p.period')->sharedLock()->pluck('p.period')->all();
    }

    /** @return array<string, string> month (YYYY-MM) => Processed or Posted: the salary results of the employee from $from on */
    public function results(int $employeeId, string $from): array
    {
        $out = [];
        foreach (DB::connection('hris')->table('payroll_results as r')->join('payroll_runs as p', 'p.id', '=', 'r.run_id')->where('r.employee_id', $employeeId)
            ->where('p.type', 'Salary')->whereIn('r.status', ['Processed', 'Posted'])->where('p.period', '>=', $from)
            ->orderBy('p.period')->sharedLock()->get(['p.period', 'r.status']) as $r) {
            $out[$r->period] = ($out[$r->period] ?? '') === 'Posted' ? 'Posted' : $r->status;
        }

        return $out;
    }
}
