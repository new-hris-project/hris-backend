<?php

namespace App\Http\Controllers\Hris;

use App\Services\Hris\AccessService;
use App\Services\Hris\AuditService;
use App\Services\Hris\EmployeeScope;
use App\Services\Hris\HrisTime;
use App\Services\Hris\Offboarding;
use App\Services\Hris\Payroll\PayrollService;
use App\Services\Hris\SalaryVault;
use App\Services\Hris\SchemaService;
use App\Services\Hris\SessionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Employee Bank Account as in Blue (UAT of the user, 04-12-2026): the active employees with and without an active account,
 * the history of one employee is the records list. Making the account inactive holds the salary: the payment leaves that
 * employee "Not paid", and the salary is paid on its own once an account is active again.
 */
class BankAccountController extends HrisController
{
    private const PAYROLL_MENU = ['Salary' => '/payroll_process', 'THR' => '/bonus_thr'];

    public function __construct(SessionService $sessions, AuditService $audit, AccessService $access, private EmployeeScope $scope, private SchemaService $schema,
        private PayrollService $payroll, private SalaryVault $vault)
    {
        parent::__construct($sessions, $audit, $access);
    }

    /** has = yes: with an active account today; no: without one (none at all, or only inactive = held) */
    public function index(Request $request)
    {
        $v = $request->validate(['has' => ['required', 'in:yes,no'], 'q' => ['nullable', 'string', 'max:100'], 'page' => ['nullable', 'integer', 'between:1,100000'],
            'limit' => ['nullable', 'integer', 'between:1,250']]);
        $menu = config('hris_new_employee.bank_menu');
        $this->allow($request, $menu, $this->schema->menus($menu)['open']);
        $today = HrisTime::today();
        $active = fn ($q) => $q->where('is_active', true)->where('effective_from', '<=', $today)->where(fn ($w) => $w->whereNull('effective_to')->orWhere('effective_to', '>=', $today));
        $now = $this->db()->table('employee_bank_accounts')->select('employee_id')->whereNull('deleted_at')->where($active);
        $q = $this->scope->employees($this->user($request))->where('employees.employment_status', 'Active')
            ->when($v['has'] === 'yes', fn ($w) => $w->whereIn('employees.id', $now), fn ($w) => $w->whereNotIn('employees.id', $now))
            ->when(trim((string) ($v['q'] ?? '')) !== '', fn ($w) => $w->where(fn ($x) => $x->where('employees.employee_no', 'like', '%'.trim($v['q']).'%')
                ->orWhere('employees.full_name', 'like', '%'.trim($v['q']).'%')));
        $limit = (int) ($v['limit'] ?? 25);
        $total = (clone $q)->count();
        $emps = $q->orderBy('employees.employee_no')->offset(((int) ($v['page'] ?? 1) - 1) * $limit)->limit($limit)
            ->get(['employees.id', 'employees.employee_no', 'employees.full_name', 'employees.company_code', 'employees.department_code', 'employees.physical_location_code']);
        $acc = $this->db()->table('employee_bank_accounts')->whereIn('employee_id', $emps->pluck('id'))->whereNull('deleted_at')->orderBy('effective_from')->orderBy('id')->get()->groupBy('employee_id');
        $names = fn (string $c) => $this->db()->table('master_records')->where('collection', $c)->pluck('name', 'record_key');
        [$banks, $cos, $deps, $locs] = [$names('/bank'), $names('/perusahaan'), $names('/department'), $names('/lokasi')];

        return $this->ok(['total' => $total, 'rows' => $emps->map(function ($e) use ($acc, $banks, $cos, $deps, $locs, $today) {
            $all = $acc[$e->id] ?? collect();
            $cur = $all->filter(fn ($a) => $a->is_active && $a->effective_from <= $today && ($a->effective_to === null || $a->effective_to >= $today))->last();

            return ['id' => $e->id, 'employee_no' => $e->employee_no, 'full_name' => $e->full_name, 'company' => $cos[$e->company_code] ?? $e->company_code,
                'organization' => $deps[$e->department_code] ?? $e->department_code, 'location' => $locs[$e->physical_location_code] ?? $e->physical_location_code,
                'accounts' => $all->count(), 'state' => $cur ? 'Active' : ($all->count() ? 'Held (inactive)' : 'No account'),
                'bank' => $cur ? ($banks[$cur->bank_code] ?? $cur->bank_code) : null, 'account_last4' => $cur?->account_last4, 'account_holder' => $cur?->account_holder,
                'account_type' => $cur?->account_type];
        })]);
    }

    /** The salaries of a payroll that were not paid at the payment because there was no active account. */
    public function unpaid(Request $request, string $id)
    {
        $run = $this->payroll->get((int) $id);
        $this->menu($request, $run);
        $today = HrisTime::today();
        $rows = $this->db()->table('payroll_payments as p')->join('payroll_results as r', 'r.id', '=', 'p.result_id')->join('employees as e', 'e.id', '=', 'r.employee_id')
            ->where('p.run_id', $run->id)->where(fn ($w) => $w->where('p.status', 'Not paid')->orWhere(fn ($x) => $x->where('p.status', 'Prepared')->where('p.method', 'No account')))
            ->whereIn('e.id', $this->scope->employees($this->user($request))->select('employees.id'))->orderBy('e.employee_no')
            ->get(['p.id', 'p.version', 'p.part', 'p.status', 'p.amount_encrypted', 'r.employee_id', 'e.employee_no', 'e.full_name']);
        // the final salary of a leaver whose exit clearance is not complete is held too (the user, 05-12-2026)
        $clear = array_flip(app(Offboarding::class)->held($rows->pluck('employee_id')->map(fn ($x) => (int) $x)->all()));
        $acc = $this->db()->table('employee_bank_accounts')->whereIn('employee_id', $rows->pluck('employee_id'))->get(['employee_id', 'is_active', 'effective_from', 'effective_to'])->groupBy('employee_id');

        return $this->ok($rows->map(function ($p) use ($acc, $today, $clear) {
            $all = $acc[$p->employee_id] ?? collect();
            $now = $all->contains(fn ($a) => $a->is_active && $a->effective_from <= $today && ($a->effective_to === null || $a->effective_to >= $today));

            return ['id' => $p->id, 'version' => $p->version, 'employee_no' => $p->employee_no, 'full_name' => $p->full_name, 'part' => $p->part === 'All' ? 'All' : \App\Services\Hris\Payroll\WageType::name($p->part), 'status' => $p->status,
                'amount' => $this->vault->open(SalaryVault::purpose('payroll_payments.amount', $p->employee_id), $p->amount_encrypted),
                'reason' => isset($clear[$p->employee_id]) ? 'Exit clearance not complete (salary held)' : ($all->count() ? 'Account inactive (salary held)' : 'No bank account'),
                'can_pay' => $now && ! isset($clear[$p->employee_id])];
        })->values());
    }

    /** Pays one Not paid salary with the account that is active now. */
    public function pay(Request $request, string $payment)
    {
        $v = $request->validate(['version' => ['required', 'integer', 'min:1'], 'date' => ['required', 'date_format:Y-m-d']]);
        $p = $this->db()->table('payroll_payments')->where('id', (int) $payment)->first() ?? throw new HrisStop(404, 'NOT_FOUND', 'This payment is not found.');
        $run = $this->payroll->get((int) $p->run_id);
        $this->menu($request, $run, 'Post');
        $me = $this->user($request);

        return $this->ok($this->atomic(function () use ($request, $p, $v, $me) {
            $p = $this->db()->table('payroll_payments as p')->join('payroll_results as r', 'r.id', '=', 'p.result_id')->join('employees as e', 'e.id', '=', 'r.employee_id')
                ->where('p.id', $p->id)->whereIn('e.id', $this->scope->employees($me)->select('employees.id'))->lockForUpdate()
                ->first(['p.*', 'r.employee_id', 'e.employee_no']) ?? throw new HrisStop(404, 'NOT_FOUND', 'This payment is not found.');
            if ($p->status !== 'Not paid') {
                throw new HrisStop(409, 'STATUS', "This salary is {$p->status}. Only a Not paid salary is paid here.");
            }
            if (app(Offboarding::class)->held([(int) $p->employee_id])) {
                throw new HrisStop(409, 'CLEARANCE', 'The exit clearance of this employee is not complete. Finish the Offboarding Clearance first.');
            }
            $a = $this->db()->table('employee_bank_accounts')->where('employee_id', $p->employee_id)->where('is_active', true)->where('effective_from', '<=', $v['date'])
                ->where(fn ($w) => $w->whereNull('effective_to')->orWhere('effective_to', '>=', $v['date']))->orderBy('effective_from')->orderBy('id')->get()->last()
                ?? throw new HrisStop(409, 'NO_ACCOUNT', 'This employee has no active bank account on that date. Make the account active first in Employee Bank Account.');
            $this->saveVersion('payroll_payments', $p->id, $v['version'], ['status' => 'Paid', 'payment_date' => $v['date'], 'method' => $a->account_type === 'CASH' ? 'Cash' : 'Transfer',
                'bank_code' => $a->bank_code, 'account_holder' => $a->account_holder, 'account_encrypted' => $a->account_encrypted, 'account_hash' => $a->account_hash,
                'account_last4' => $a->account_last4], $me);
            $this->audit->add(['action' => 'Pay held salary', 'route' => config('hris_new_employee.bank_menu'), 'record' => '#'.$p->id.' '.$p->employee_no, 'detail' => $v['date']], $me);

            return ['id' => $p->id, 'status' => 'Paid'];
        }));
    }

    private function menu(Request $request, object $run, ?string $button = null): void
    {
        $m = self::PAYROLL_MENU[$run->type];
        $this->allow($request, $m, $this->schema->menus($m)[$button === null ? 'open' : 'edit'], $button);
    }
}
