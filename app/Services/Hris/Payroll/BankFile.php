<?php

namespace App\Services\Hris\Payroll;

use App\Services\Hris\SalaryService;
use App\Services\Hris\SalaryVault;
use App\Services\Hris\SensitiveData;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The confirmed payments of a payroll part with the accounts that were used: the bank file of Payroll Process and the
 * Salary Payment report (which shows one page of it, the user 16-12-2026). The query gives the light columns of every
 * payment, so a report can filter and add up the whole month; details() adds the account, the salary decision and the
 * other columns only to the rows that are shown.
 */
class BankFile
{
    /** The company, payroll location and employment type of the month; a result of before HRIS may not have them, then those of the employee. */
    public const COMPANY = "COALESCE(NULLIF(r.company_code, ''), e.company_code)";

    public const LOCATION = "COALESCE(NULLIF(r.payroll_location_code, ''), e.payroll_location_code)";

    public const TYPE = "COALESCE(NULLIF(r.employee_type_code, ''), e.employee_type_code)";

    public function __construct(private SalaryVault $vault, private SensitiveData $sensitive)
    {
    }

    /** The paid payments of the part, of the employees in $scope (a query of employee ids), in the order of the Employee ID. */
    public function query(object $run, string $part, Builder $scope): Builder
    {
        return DB::connection('hris')->table('payroll_payments as p')->join('payroll_results as r', 'r.id', '=', 'p.result_id')->join('employees as e', 'e.id', '=', 'r.employee_id')
            ->where('p.run_id', $run->id)->where('p.status', 'Paid')->whereIn('p.part', app(PayrollService::class)->partValues($part))
            ->whereIn('e.id', $scope)->orderBy('e.employee_no');
    }

    /** The columns that details() needs. */
    public static function columns(): array
    {
        return ['p.*', 'r.employee_id', 'e.employee_no', 'e.full_name', 'e.join_date', 'r.join_date as r_join', 'r.company_code', 'r.department_code', 'r.job_title_code',
            'r.job_level_code', 'r.physical_location_code', 'r.payroll_location_code', 'e.company_code as e_company', 'e.department_code as e_department', 'e.job_title_code as e_title',
            'e.job_level_code as e_level', 'e.payroll_location_code as e_pay_location'];
    }

    /** The amount of one payment. */
    public function amount(object $p): string
    {
        return (string) $this->vault->open(SalaryVault::purpose('payroll_payments.amount', $p->employee_id), $p->amount_encrypted);
    }

    /** The rows of the bank file: the account type, the salary decision in force and who confirmed the payment. */
    public function details(object $run, Collection $rows): Collection
    {
        $db = DB::connection('hris');
        $banks = $db->table('master_records')->where('collection', '/bank')->pluck('name', 'record_key');
        $ids = $rows->pluck('employee_id')->unique()->values()->all();
        $end = date('Y-m-t', strtotime($run->period.'-01'));
        $types = $db->table('employee_bank_accounts')->whereIn('employee_id', $ids)->whereNotNull('account_hash')->get(['employee_id', 'account_hash', 'account_type'])
            ->mapWithKeys(fn ($a) => [$a->employee_id.'|'.$a->account_hash => $a->account_type]);
        $decisions = $db->table('transactions')->whereIn('type', ['/trn_personal_salary', config('hris_new_employee.type')])->where('status', 'Posted')
            ->whereIn('employee_id', $ids)->where('effective_date', '<=', $end)->orderBy('effective_date')->orderBy('id')->get(['employee_id', 'number', 'effective_date', 'effective_to', 'id'])->keyBy('employee_id');
        // a Mass Salary Changes SK counts as the salary decision of each of its employees (the user, 11-12-2026)
        foreach ($db->table('transactions as t')->join('transaction_employees as m', 'm.transaction_id', '=', 't.id')->where('t.type', SalaryService::MASS)
            ->where('t.status', 'Posted')->whereIn('m.employee_id', $ids)->where('t.effective_date', '<=', $end)
            ->get(['m.employee_id', 't.number', 't.effective_date', 't.effective_to', 't.id']) as $m) {
            $d = $decisions[$m->employee_id] ?? null;
            if ($d === null || [(string) $m->effective_date, (int) $m->id] > [(string) $d->effective_date, (int) $d->id]) {
                $decisions[$m->employee_id] = $m;
            }
        }
        $template = $db->table('employee_assignments')->where('type', 'SALARY_TEMPLATE')->where('is_active', true)->whereIn('employee_id', $ids)
            ->where(fn ($q) => $q->whereNull('effective_from')->orWhere('effective_from', '<=', $end))->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $end))
            ->orderBy('effective_from')->orderBy('id')->pluck('code', 'employee_id');
        $users = $db->table('users')->whereIn('id', $rows->pluck('updated_by')->filter()->unique())->pluck('name', 'id');

        return $rows->map(fn ($p) => ['employee_no' => $p->employee_no, 'full_name' => $p->full_name, 'method' => $p->method, 'bank_code' => $p->bank_code, 'bank' => $banks[$p->bank_code] ?? null,
            'account' => $p->method === 'Transfer' ? $this->sensitive->open('employee:bank_account', $p->account_encrypted) : null, 'account_holder' => $p->account_holder,
            'amount' => $this->amount($p),
            'part' => $p->part === 'All' ? 'All' : WageType::name($p->part), 'payment_date' => $p->payment_date, 'account_type' => $p->method === 'Cash' ? 'CASH' : ($types[$p->employee_id.'|'.$p->account_hash] ?? null),
            // a result of before HRIS may not have the job; then the job of the employee is shown. The location is the PAYROLL location of the
            // month, never the physical one (the user, 16-12-2026): the same as the Location filter (LOCATION)
            'company_code' => $p->company_code ?: $p->e_company, 'department_code' => $p->department_code ?: $p->e_department, 'job_title_code' => $p->job_title_code ?: $p->e_title,
            'job_level_code' => $p->job_level_code ?: $p->e_level, 'location_code' => $p->payroll_location_code ?: $p->e_pay_location, 'join_date' => $p->r_join ?: $p->join_date, 'template' => $template[$p->employee_id] ?? null,
            'decision_no' => $decisions[$p->employee_id]->number ?? null, 'decision_date' => $decisions[$p->employee_id]->effective_date ?? null,
            'decision_end' => $decisions[$p->employee_id]->effective_to ?? null, 'updated_at' => $p->updated_at ?? $p->created_at, 'updated_by' => $users[$p->updated_by ?? 0] ?? null])->values();
    }
}
