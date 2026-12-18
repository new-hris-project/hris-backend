<?php

namespace App\Services\Hris;

use Illuminate\Support\Facades\DB;

/**
 * The salary that is in force on a date. A posted salary decision (SK) counts from its effective date; it never replaces
 * the earlier amounts. The basic salary of the employee table is the opening salary, from before the first SK that
 * changes it.
 */
class SalaryService
{
    public const TYPE = '/trn_personal_salary';

    /** Mass Salary Changes: the header has no employee, every line has its employee */
    public const MASS = '/mass_salary_change';

    /** transactions with salary rows; the rows of a new employee count from the join date */
    private const TYPES = [self::TYPE, '/new_employee'];

    public function __construct(private SalaryVault $vault)
    {
    }

    /** @return array{basic: ?string, items: array<string, string>} an item of 0 is stopped, so it is not in the list */
    public function at(int $employeeId, string $date, ?int $except = null): array
    {
        return $this->all([$employeeId], $date, $except)[$employeeId] ?? ['basic' => null, 'items' => []];
    }

    /**
     * @param  int[]  $employeeIds
     * @return array<int, array{basic: ?string, items: array<string, string>}>
     */
    public function all(array $employeeIds, string $date, ?int $except = null): array
    {
        $db = DB::connection('hris');
        $out = [];
        foreach (array_chunk($employeeIds, 500) as $ids) {
            foreach ($db->table('employees')->whereIn('id', $ids)->get(['id', 'base_salary_encrypted']) as $e) {
                $out[$e->id] = ['basic' => $this->vault->open(SalaryVault::purpose('employees.base_salary', $e->id), $e->base_salary_encrypted), 'items' => []];
            }
            // the same date: the newest SK wins
            $lines = $db->table('transaction_lines as l')->join('transactions as t', 't.id', '=', 'l.transaction_id')
                ->whereIn('t.type', self::TYPES)->where('t.status', 'Posted')->whereIn('t.employee_id', $ids)->where('t.effective_date', '<=', $date)
                ->when($except, fn ($q) => $q->where('t.id', '<>', $except))
                ->get(['t.employee_id', 't.effective_date', 't.id', 'l.line_no', 'l.item_code', 'l.amount_encrypted'])->all();
            // Mass Salary Changes: one SK of many employees, the employee is on the line (the user, 11-12-2026)
            $mass = $db->table('transaction_lines as l')->join('transactions as t', 't.id', '=', 'l.transaction_id')
                ->where('t.type', self::MASS)->where('t.status', 'Posted')->whereIn('l.employee_id', $ids)->where('t.effective_date', '<=', $date)
                ->when($except, fn ($q) => $q->where('t.id', '<>', $except))
                ->get(['l.employee_id', 't.effective_date', 't.id', 'l.line_no', 'l.item_code', 'l.amount_encrypted'])->all();
            // in the order of effective date, SK and line a later line of the same item replaces an earlier one, so only the last
            // line of each item is opened (U-05 18-12-2026: every SK line since the first SK was sorted and opened, 4.5 s for 19,000
            // employees); the same result
            $basic = config('hris.basic_items');
            $last = [];
            foreach ([$lines, $mass] as $list) {
                foreach ($list as $l) {
                    $key = in_array($l->item_code, $basic, true) ? "\0basic" : (string) $l->item_code;
                    $o = $last[$l->employee_id][$key] ?? null;
                    if ($o === null || ([(string) $l->effective_date, (int) $l->id, (int) $l->line_no] <=> [(string) $o->effective_date, (int) $o->id, (int) $o->line_no]) > 0) {
                        $last[$l->employee_id][$key] = $l;
                    }
                }
            }
            foreach ($last as $list) {
                foreach ($list as $key => $l) {
                    $amount = $this->vault->open(SalaryVault::purpose('transaction_lines.amount', $l->employee_id), $l->amount_encrypted);
                    if ($key === "\0basic") {
                        $out[$l->employee_id]['basic'] = $amount;
                    } else {
                        $out[$l->employee_id]['items'][$l->item_code] = $amount;
                    }
                }
            }
        }
        foreach ($out as &$e) {
            $e['items'] = array_filter($e['items'], fn ($v) => $v !== null && bccomp($v, '0', 2) !== 0);
            ksort($e['items']);
        }

        return $out;
    }
}
