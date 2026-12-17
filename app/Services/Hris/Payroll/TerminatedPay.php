<?php

namespace App\Services\Hris\Payroll;

use App\Services\Hris\SalaryService;
use Illuminate\Support\Facades\DB;

/**
 * Monthly Salary Terminated Employee (the user, findings A2-29..A2-31, 16-12-2026):
 *  - an employee is shown only in the 2 months after the resign month (resign August: September and October), never in the
 *    resign month itself;
 *  - the salary items paid are the items of the salary template of the employee in the resign month;
 *  - the payment adds to the bruto of the resign month: the final tax of the resign year is calculated again (1721-A1 Pembetulan),
 *    also when it is paid in January or February of the next year (O-21, 17-12-2026).
 */
final class TerminatedPay
{
    /** The months after the resign month in which the employee can be paid here. */
    public const MONTHS = 2;

    /** The first and the last resign date shown in month $p (Y-m): the 2 months before it. @return array{0:string, 1:string} */
    public static function window(string $p): array
    {
        $start = new \DateTimeImmutable($p.'-01');

        return [$start->modify('-'.self::MONTHS.' months')->format('Y-m-d'), $start->modify('-1 day')->format('Y-m-d')];
    }

    /** The resign months shown in month $p, the oldest first. @return string[] */
    public static function resignMonths(string $p): array
    {
        $start = new \DateTimeImmutable($p.'-01');
        $out = [];
        for ($k = self::MONTHS; $k >= 1; $k--) {
            $out[] = $start->modify("-$k months")->format('Y-m');
        }

        return $out;
    }

    /** The months of the payment of resign date $resign: the 2 months after the resign month. @return string[] */
    public static function payMonths(string $resign): array
    {
        $m = new \DateTimeImmutable(substr($resign, 0, 7).'-01');
        $out = [];
        for ($k = 1; $k <= self::MONTHS; $k++) {
            $out[] = $m->modify("+$k months")->format('Y-m');
        }

        return $out;
    }

    /** Why month $p cannot pay an employee who resigned on $resign here; null when it can. */
    public static function refusal(?string $resign, string $p): ?string
    {
        if (! $resign || $resign >= $p.'-01') {
            return 'Did not leave before '.$p.': this employee is in the Monthly Salary of the month.';
        }
        $months = self::payMonths($resign);
        if (! in_array($p, $months, true)) {
            return 'Resigned in '.substr($resign, 0, 7).': can be paid here only in '.implode(' or ', $months).'. Pay it with Mantan Pegawai.';
        }
        // resign Nov/Dec paid in Jan/Feb of the next year: a correction (Pembetulan) of the resign year (the user, O-21 17-12-2026)

        return null;
    }

    /**
     * The salary template of each employee on his resign date and its items (master Salary Template).
     *
     * @param  array<int, string>  $resign  employee id => resign date
     * @return array<int, array{code:string, items:string[]}>
     */
    public static function templates(array $resign): array
    {
        if (! $resign) {
            return [];
        }
        $db = DB::connection('hris');
        $rows = $db->table('employee_assignments')->where('type', 'SALARY_TEMPLATE')->where('is_active', true)->whereIn('employee_id', array_keys($resign))
            ->orderBy('effective_from')->orderBy('id')->get(['employee_id', 'code', 'effective_from']);
        $code = [];
        foreach ($rows as $r) {
            $at = $resign[$r->employee_id];
            // the last one that starts on or before the resign date, else the first (as PayrollData::pick)
            if (! isset($code[$r->employee_id]) || $r->effective_from === null || (string) $r->effective_from <= $at) {
                $code[$r->employee_id] = (string) $r->code;
            }
        }
        $items = $db->table('master_records')->where('collection', '/template_gaji')->whereIn('record_key', array_unique(array_values($code)) ?: [''])
            ->where('status', '<>', 'Deleted')->pluck('data', 'record_key')
            ->map(fn ($d) => array_values(array_filter(array_map('trim', explode(',', (string) (json_decode((string) $d, true)['tpl_items'] ?? ''))))));
        $out = [];
        foreach ($code as $id => $c) {
            $out[$id] = ['code' => $c, 'items' => $items[$c] ?? []];
        }

        return $out;
    }

    /**
     * The last posted salary decision (Individual Salary Changes, New Employee, Mass Salary Changes) of each employee on his resign date.
     *
     * @param  array<int, string>  $resign  employee id => resign date
     * @return array<int, array{number:?string, effective_date:?string}>
     */
    public static function decisions(array $resign): array
    {
        if (! $resign) {
            return [];
        }
        $db = DB::connection('hris');
        $all = $db->table('transactions')->whereIn('type', ['/trn_personal_salary', config('hris_new_employee.type')])->where('status', 'Posted')
            ->whereIn('employee_id', array_keys($resign))->get(['employee_id', 'number', 'effective_date', 'id'])
            ->merge($db->table('transactions as t')->join('transaction_employees as m', 'm.transaction_id', '=', 't.id')->where('t.type', SalaryService::MASS)
                ->where('t.status', 'Posted')->whereIn('m.employee_id', array_keys($resign))->get(['m.employee_id', 't.number', 't.effective_date', 't.id']));
        $out = [];
        foreach ($all as $d) {
            if ($d->effective_date === null || (string) $d->effective_date > $resign[$d->employee_id]) {
                continue;
            }
            $now = $out[$d->employee_id] ?? null;
            if ($now === null || [(string) $d->effective_date, (int) $d->id] > [$now['effective_date'], $now['id']]) {
                $out[$d->employee_id] = ['number' => $d->number, 'effective_date' => (string) $d->effective_date, 'id' => (int) $d->id];
            }
        }

        return $out;
    }

    /** The salary template items of the employee in his resign month; null when he has no template with items (nothing is limited). */
    public static function items(int $employee, string $resign): ?array
    {
        $t = self::templates([$employee => $resign])[$employee] ?? null;

        return $t && $t['items'] ? $t['items'] : null;
    }

    /**
     * The tax correction of a processed payment (result totals of the month): the yearly tax before and after the payment.
     * Before = what the year had with the final tax already withheld; after = the yearly tax again with this payment as income of the
     * resign month. null when the result has no final tax again (not a payment after leaving).
     */
    public static function correction(array $t): ?array
    {
        $f = $t['final'] ?? null;
        if (! is_array($f) || empty($f['refinal'])) {
            return null;
        }
        $pay = (string) ($t['bruto'] ?? '0');
        $year = (string) ($f['bruto'] ?? '0');
        $before = ['bruto' => Q::text(Q::sub($year, $pay)), 'pph' => Q::text($f['terPaid'] ?? 0)];
        $after = ['bruto' => Q::text($year), 'pph' => Q::text($f['taxDue'] ?? 0)];

        return ['from' => $f['from'] ?? null, 'to' => $f['to'] ?? null, 'reason' => $f['reason'] ?? null, 'before' => $before, 'after' => $after,
            'difference' => ['bruto' => Q::text($pay), 'pph' => Q::text($f['last'] ?? 0)], 'tunj' => Q::text($t['gu']['X'] ?? 0)];
    }
}
