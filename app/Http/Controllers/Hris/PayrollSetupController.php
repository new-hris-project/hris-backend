<?php

namespace App\Http\Controllers\Hris;

use App\Services\Hris\AccessService;
use App\Services\Hris\AuditService;
use App\Services\Hris\EmployeeScope;
use App\Services\Hris\HrisTime;
use App\Services\Hris\ModuleStore;
use App\Services\Hris\Payroll\LoanSchedule;
use App\Services\Hris\Payroll\Q;
use App\Services\Hris\Payroll\Rules;
use App\Services\Hris\PayrollLock;
use App\Services\Hris\SalaryVault;
use App\Services\Hris\SchemaService;
use App\Services\Hris\SessionService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** The yearly rate of the performance allowance, the elimination of a loan, and the payments of BPJS and tax. */
class PayrollSetupController extends HrisController
{
    private const RATE = '/tp_rate_annual';

    private const LOAN = '/loan_elimination';

    private const SALARY_DEDUCTION = 'Deduct from salary (one time)';

    /** type => menu */
    private const PAID = ['BPJS_TK' => '/rpt_jamsostek', 'BPJS_KES' => '/rpt_bpjs_kes', 'PPH21' => '/rpt_pph_rekap', 'EBUPOT' => '/rpt_pph_rekap'];

    public function __construct(SessionService $sessions, AuditService $audit, AccessService $access, private EmployeeScope $scope, private SchemaService $schema,
        private ModuleStore $store, private SalaryVault $vault, private PayrollLock $payroll)
    {
        parent::__construct($sessions, $audit, $access);
    }

    public function rates(Request $request)
    {
        $this->may($request, self::RATE);

        return $this->ok(array_map(fn ($r) => $this->rateView($r), array_reverse($this->store->all(self::RATE))));
    }

    /** Saves the draft of a year and scope. There is one draft; posting makes it the version that payroll uses. */
    public function saveRate(Request $request)
    {
        $v = $request->validate([
            'year' => ['required', 'integer', 'between:2000,2200'],
            'scope' => ['required', 'in:All employees,Business Unit,Business Group,Company'],
            'code' => ['nullable', 'string', 'max:50'],
            'version' => ['nullable', 'integer', 'min:1'],
            // one salary item with its 12 rates (the user, 04-12-2026), or TP and IK together as before
            'item' => ['nullable', 'string', 'max:50'],
            'rate' => ['required_with:item', 'array', 'size:12'], 'rate.*' => ['required', 'numeric', 'between:-100,1000'],
            'tp' => ['required_without:item', 'array', 'size:12'], 'tp.*' => ['required', 'numeric', 'between:-100,1000'],
            'ik' => ['required_without:item', 'array', 'size:12'], 'ik.*' => ['required', 'numeric', 'between:-100,1000'],
        ]);
        $item = (string) ($v['item'] ?? '');
        if ($item !== '') {
            $m = $this->db()->table('master_records')->where('collection', '/komponen_gaji')->where('record_key', $item)->where('status', 'Active')->value('data');
            $m = $m === null ? null : (json_decode($m, true) ?: []);
            if ($m === null || ($m['metode'] ?? '') !== 'Individual' || ($m['variabel'] ?? '') !== 'Yes' || in_array($item, config('hris.basic_items'), true)) {
                throw new HrisStop(422, 'ITEM', 'Choose an active salary item with the method Individual and Variable = Yes, other than the basic salary.');
            }
        }
        $this->may($request, self::RATE, 'Edit');
        $me = $this->user($request);
        $master = ['Business Unit' => '/unit_bisnis', 'Business Group' => '/group_bisnis', 'Company' => '/perusahaan'][$v['scope']] ?? null;
        $code = $master === null ? '' : (string) ($v['code'] ?? '');
        if ($master !== null && ! $this->db()->table('master_records')->where('collection', $master)->where('record_key', $code)->where('status', 'Active')->exists()) {
            throw new HrisStop(422, 'CODE', 'This code is not found or not active.');
        }
        $this->rateScope($me, $v['scope'], $code);

        return $this->ok($this->fresh(function () use ($v, $code, $me, $item) {
            $this->lockRates();
            $same = array_filter($this->store->all(self::RATE), fn ($r) => (int) $r->fields['tahun'] === (int) $v['year'] && ($r->fields['scope'] ?? '') === $v['scope'] && (string) ($r->fields['scode'] ?? '') === $code && (string) ($r->fields['item'] ?? '') === $item);
            if (array_filter($same, fn ($r) => $r->status === 'Approved')) {
                throw new HrisStop(409, 'STATUS', 'This rate is approved. Unapprove it first to change it.');
            }
            $draft = array_values(array_filter($same, fn ($r) => $r->status === 'Draft'))[0] ?? null;
            $number = $draft ? (int) $draft->fields['ver'] : max([0, ...array_map(fn ($r) => (int) $r->fields['ver'], $same)]) + 1;
            $data = ['tahun' => (string) $v['year'], 'scope' => $v['scope'], 'scode' => $code, 'ver' => (string) $number]
                + ($item === '' ? ['tp' => array_map(Q::text(...), $v['tp']), 'ik' => array_map(Q::text(...), $v['ik'])] : ['item' => $item, 'rate' => array_map(Q::text(...), $v['rate'])]);
            $key = implode('|', $item === '' ? [$v['year'], $v['scope'], $code, $number] : [$v['year'], $v['scope'], $code, $item, $number]);
            if ($draft) {
                $this->saveVersion('module_records', $draft->id, (int) ($v['version'] ?? 0), $this->store->columns(self::RATE, $draft->record_key, $data), $me);
                $id = $draft->id;
            } else {
                $id = $this->db()->table('module_records')->insertGetId($this->store->columns(self::RATE, $key, $data) + ['collection' => self::RATE, 'record_key' => $key, 'status' => 'Draft', 'created_at' => HrisTime::now(), 'created_by' => $me->id]);
            }
            $this->audit->add(['action' => $draft ? 'Edit' : 'Add', 'route' => self::RATE, 'record' => $key, 'after' => $data], $me);

            return $this->rate($id);
        }));
    }

    /** Save → Approve → Post (the user, 04-12-2026): an approved rate cannot be changed; Unapprove makes it a draft again. */
    public function approveRate(Request $request, string $id, string $action)
    {
        $v = $request->validate(['version' => ['required', 'integer', 'min:1']]);
        $this->may($request, self::RATE, 'Approve');
        $me = $this->user($request);
        [$from, $to] = $action === 'approve' ? ['Draft', 'Approved'] : ['Approved', 'Draft'];

        return $this->ok($this->fresh(function () use ($id, $v, $me, $from, $to, $action) {
            $this->lockRates();
            $row = array_values(array_filter($this->store->all(self::RATE, $from), fn ($r) => $r->id === (int) $id))[0]
                ?? throw new HrisStop(409, 'STATUS', "Only a rate with the status $from can be changed with this button.");
            $this->rateScope($me, (string) ($row->fields['scope'] ?? ''), (string) ($row->fields['scode'] ?? ''));
            $this->saveVersion('module_records', $row->id, $v['version'], ['status' => $to], $me);
            $this->audit->add(['action' => ucfirst($action), 'route' => self::RATE, 'record' => $row->record_key], $me);

            return $this->rate($row->id);
        }));
    }

    /** A draft was never used by payroll, so it can be deleted (the user, 05-12-2026). A posted rate stays. */
    public function deleteRate(Request $request, string $id)
    {
        $v = $request->validate(['version' => ['required', 'integer', 'min:1']]);
        $this->may($request, self::RATE, 'Delete');
        $me = $this->user($request);

        return $this->ok($this->fresh(function () use ($id, $v, $me) {
            $this->lockRates();
            $row = array_values(array_filter($this->store->all(self::RATE, 'Draft'), fn ($r) => $r->id === (int) $id))[0]
                ?? throw new HrisStop(409, 'STATUS', 'Only a draft rate can be deleted. Unapprove it first; a posted rate stays.');
            $this->rateScope($me, (string) ($row->fields['scope'] ?? ''), (string) ($row->fields['scode'] ?? ''));
            if ((int) $row->version !== (int) $v['version']) {
                throw new HrisStop(409, 'CHANGED', 'Someone else changed this rate. Reload it and try again.');
            }
            $this->saveVersion('module_records', $row->id, (int) $row->version, ModuleStore::deleted($row), $me);
            $this->audit->add(['action' => 'Delete', 'route' => self::RATE, 'record' => $row->record_key, 'before' => ['status' => 'Draft'], 'after' => ['status' => 'Deleted']], $me);

            return ['id' => $row->id, 'status' => 'Deleted'];
        }));
    }

    /** A month with posted payroll keeps the rate it was paid with. */
    public function postRate(Request $request, string $id)
    {
        $v = $request->validate(['version' => ['required', 'integer', 'min:1']]);
        $this->may($request, self::RATE, 'Post');
        $me = $this->user($request);

        return $this->ok($this->fresh(function () use ($id, $v, $me) {
            $this->lockRates();
            $draft = array_values(array_filter($this->store->all(self::RATE, 'Approved'), fn ($r) => $r->id === (int) $id))[0] ?? throw new HrisStop(409, 'STATUS', 'Only an approved rate can be posted. Approve it first.');
            $f = $draft->fields;
            $this->rateScope($me, (string) ($f['scope'] ?? ''), (string) ($f['scode'] ?? ''));
            $before = null;
            foreach ($this->store->all(self::RATE, 'Posted') as $r) {
                if ([(int) $r->fields['tahun'], $r->fields['scope'] ?? '', (string) ($r->fields['scode'] ?? ''), (string) ($r->fields['item'] ?? '')] === [(int) $f['tahun'], $f['scope'], (string) $f['scode'], (string) ($f['item'] ?? '')] && ($before === null || (int) $r->fields['ver'] > (int) $before['ver'])) {
                    $before = $r->fields;
                }
            }
            // a processed month too, and the first rate of a year counts against 0 (findings 11-12-2026)
            $last = $this->db()->table('payroll_results as r')->join('payroll_runs as p', 'p.id', '=', 'r.run_id')->where('p.type', 'Salary')->whereIn('r.status', ['Processed', 'Posted'])
                ->where('p.period', 'like', $f['tahun'].'-%')->sharedLock()->max('p.period');
            for ($m = 0; $last !== null && $m < (int) substr($last, 5); $m++) {
                foreach (($f['item'] ?? '') === '' ? ['tp', 'ik'] : ['rate'] as $k) {
                    if (Q::cmp($before[$k][$m] ?? 0, $f[$k][$m]) !== 0) {
                        throw new HrisStop(409, 'PAYROLL_PROCESSED', sprintf('The payroll of %s-%02d is already processed or posted and uses this rate. Unpost and ungenerate it in Payroll Process first, or keep the rate of the months up to %s. Nothing was changed.', $f['tahun'], $m + 1, $last));
                    }
                }
            }
            $this->saveVersion('module_records', $draft->id, $v['version'], ['status' => 'Posted'], $me);
            $this->audit->add(['action' => 'Post', 'route' => self::RATE, 'record' => $draft->record_key], $me);

            return $this->rate($draft->id);
        }));
    }

    /** The balance of a loan at the end of a month. After an employee left, it stays as it was. */
    public function loans(Request $request)
    {
        $v = $request->validate(['period' => ['required', 'regex:/^(19|20)\d{2}-(0[1-9]|1[0-2])$/'], 'page' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'between:1,250'], 'search' => ['nullable', 'string', 'max:100'], 'state' => ['nullable', 'in:open,closed']]);
        $state = $v['state'] ?? null;
        // Loan Application › status Running / Paid off (UAT 13-12-2026) reads the balances with the rights of Loan Application too
        $this->may($request, $state !== null && ! $this->access->canOpen($this->user($request), $this->schema->menus(self::LOAN)['open']) ? '/employee_loan' : self::LOAN);
        $q = $this->loanQuery($request);
        if (! isset($v['page'])) {
            return $this->ok($q->orderBy('e.full_name')->orderBy('l.id')->get($this->loanColumns())->map(fn ($l) => $this->loanView($l, $v['period'])));
        }
        // one page for the Loan Elimination screen (3,000+ loans took 7 s, 09-12-2026): only the balances of the page are worked out
        $s = trim((string) ($v['search'] ?? ''));
        if ($s !== '') {
            $like = '%'.addcslashes($s, '%_\\').'%';
            $q->where(fn ($w) => $w->where('e.employee_no', 'like', $like)->orWhere('e.full_name', 'like', $like));
        }
        // state (UAT 13-12-2026), at the end of the month: open = a balance is left (Loan Elimination; a loan eliminated in this month or
        // later stays, for Unpost), closed = paid off (the last installment is in or before the month; for an employee who left, the
        // month he left, as loanView) or eliminated by then (Loan Application › Paid off)
        if ($state !== null) {
            $p = str_replace('-', '', $v['period']);
            $done = "PERIOD_DIFF(CASE WHEN e.employment_status <> 'Active' AND e.resign_date IS NOT NULL AND DATE_FORMAT(e.resign_date, '%Y%m') < ? THEN DATE_FORMAT(e.resign_date, '%Y%m') ELSE ? END, REPLACE(l.first_installment_period, '-', '')) + 1 >= l.tenor";
            $end = Rules::last($v['period']);
            $state === 'open'
                ? $q->where(fn ($w) => $w->where('l.eliminated_at', '>=', $v['period'].'-01')->orWhere(fn ($a) => $a->whereNull('l.eliminated_at')->whereRaw("NOT ($done)", [$p, $p])))
                : $q->where(fn ($w) => $w->where('l.eliminated_at', '<=', $end)->orWhere(fn ($a) => $a->where(fn ($b) => $b->whereNull('l.eliminated_at')->orWhere('l.eliminated_at', '>', $end))->whereRaw($done, [$p, $p])));
        }
        $limit = (int) ($v['limit'] ?? 25);
        $total = (clone $q)->count();
        $rows = $q->orderBy('e.full_name')->orderBy('l.id')->offset(((int) $v['page'] - 1) * $limit)->limit($limit)->get($this->loanColumns())->map(fn ($l) => $this->loanView($l, $v['period']));
        // a loan that a THR paid off before its last installment has no balance either (the count can be a little more then)
        if ($state === 'open') {
            $rows = $rows->filter(fn ($l) => $l['eliminated_at'] !== null || Q::pos($l['outstanding']));
        }

        return $this->ok(['total' => $total, 'rows' => $rows->values()]);
    }

    public function eliminate(Request $request, string $id)
    {
        $v = $request->validate(['version' => ['required', 'integer', 'min:1'], 'date' => ['required', 'date_format:Y-m-d'],
            'type' => ['required', 'in:'.self::SALARY_DEDUCTION.',Paid in cash,Write-off'], 'reason' => ['required', 'string', 'max:1000']]);
        $this->may($request, self::LOAN, 'Edit');
        $me = $this->user($request);

        return $this->ok($this->fresh(function () use ($request, $id, $v, $me) {
            $l = $this->lockLoan($request, (int) $id);
            $period = substr($v['date'], 0, 7);
            $this->notPaid($l, $period);
            if ($l->eliminated_at !== null || $period < $l->first_installment_period) {
                throw new HrisStop(409, 'STATUS', $l->eliminated_at !== null ? 'This loan is already eliminated.' : 'The loan starts after this month.');
            }
            $out = Q::n($this->loanView($l, Rules::month($period, -1))['outstanding']);
            if (! Q::pos($out)) {
                throw new HrisStop(409, 'PAID', 'This loan has no balance any more.');
            }
            $this->saveVersion('employee_loans', $l->id, $v['version'], ['tenor' => max(0, Rules::months($l->first_installment_period, $period)), 'eliminated_at' => $v['date'],
                'eliminated_amount_encrypted' => $this->vault->seal(SalaryVault::purpose('employee_loans.eliminated_amount', $l->employee_id), Q::text($out)),
                'elimination_type' => $v['type'], 'elimination_reason' => $v['reason']], $me);
            if ($v['type'] === self::SALARY_DEDUCTION) {
                $this->deduct($l, $period, Q::text($out), $me);
            }
            $this->audit->add(['action' => 'Eliminate', 'route' => self::LOAN, 'record' => 'Loan '.($l->number ?? '#'.$l->id).' '.$l->employee_no, 'detail' => $v['date'].' '.$v['type'].': '.$v['reason']], $me);

            return $this->loanView($this->loanQuery($request)->where('l.id', $l->id)->first($this->loanColumns()), $period);
        }));
    }

    public function undoElimination(Request $request, string $id)
    {
        $v = $request->validate(['version' => ['required', 'integer', 'min:1']]);
        $this->may($request, self::LOAN, 'Unpost');
        $me = $this->user($request);

        return $this->ok($this->fresh(function () use ($request, $id, $v, $me) {
            $l = $this->lockLoan($request, (int) $id);
            if ($l->eliminated_at === null) {
                throw new HrisStop(409, 'STATUS', 'This loan is not eliminated.');
            }
            $this->notPaid($l, substr($l->eliminated_at, 0, 7));
            $this->saveVersion('employee_loans', $l->id, $v['version'], ['tenor' => $l->original_tenor, 'eliminated_at' => null, 'eliminated_amount_encrypted' => null, 'elimination_type' => null, 'elimination_reason' => null], $me);
            $this->db()->table('transactions')->where('type', '/ScreenSalaryAdjustment')->where('employee_id', $l->employee_id)->where('legacy_table', 'loan_elimination')
                ->where('legacy_id', 'like', $l->id.'|%')->where('status', 'Posted')
                ->update(['status' => 'Canceled', 'canceled_at' => HrisTime::now(), 'canceled_by' => $me->id, 'cancel_reason' => 'Elimination unposted', 'updated_at' => HrisTime::now(), 'updated_by' => $me->id]);
            $this->audit->add(['action' => 'Unpost', 'route' => self::LOAN, 'record' => 'Loan '.($l->number ?? '#'.$l->id).' '.$l->employee_no], $me);

            return $this->loanView($this->loanQuery($request)->where('l.id', $l->id)->first($this->loanColumns()), substr($l->eliminated_at, 0, 7));
        }));
    }

    public function statutory(Request $request)
    {
        $v = $request->validate(['type' => ['required', 'in:'.implode(',', array_keys(self::PAID))], 'period' => ['required', 'regex:/^(19|20)\d{2}-(0[1-9]|1[0-2])$/']]);
        $this->may($request, self::PAID[$v['type']]);

        return $this->ok($this->db()->table('statutory_payments as s')->leftJoin('employees as e', 'e.id', '=', 's.employee_id')->where('s.type', $v['type'])->where('s.period', $v['period'])
            ->where(fn ($q) => $q->whereNull('s.employee_id')->orWhereIn('s.employee_id', $this->scope->employees($this->user($request))->select('employees.id')))
            ->orderBy('s.registration_code')->orderBy('s.id')->get(['s.*', 'e.employee_no'])->map(fn ($s) => $this->paidView($s)));
    }

    /** One row per type, month, registration and employee. Saving again changes that row. */
    public function saveStatutory(Request $request)
    {
        $v = $request->validate([
            'type' => ['required', 'in:'.implode(',', array_keys(self::PAID))],
            'period' => ['required', 'regex:/^(19|20)\d{2}-(0[1-9]|1[0-2])$/'],
            'registration_code' => ['nullable', 'string', 'max:50'],
            'employee_no' => ['nullable', 'string', 'max:30'],
            'version' => ['nullable', 'integer', 'min:1'],
            'reference_number' => ['nullable', 'string', 'max:100'],
            'payment_date' => ['nullable', 'date_format:Y-m-d'],
            'amounts' => ['required', 'array', 'min:1', 'max:20'],
            'amounts.*' => ['required', 'string', 'regex:/^-?\d{1,16}(\.\d{1,2})?$/'],
        ]);
        foreach (array_keys($v['amounts']) as $k) {
            if (! preg_match('/^[a-z0-9_]{1,30}$/i', (string) $k)) {
                throw new HrisStop(422, 'INVALID', 'The names of the amounts are not correct.');
            }
        }
        $this->may($request, self::PAID[$v['type']], 'Edit');
        $me = $this->user($request);

        return $this->ok($this->fresh(function () use ($v, $me) {
            $this->lockRates('lock.statutory');
            $code = (string) ($v['registration_code'] ?? '');
            $employee = ($v['employee_no'] ?? '') === '' ? null : ($this->scope->employees($me)->where('employees.employee_no', $v['employee_no'])->value('employees.id') ?? throw new HrisStop(422, 'EMPLOYEE', 'This employee is not found.'));
            $key = ['type' => $v['type'], 'period' => $v['period'], 'registration_code' => $code];
            $old = $this->db()->table('statutory_payments')->where($key)->when($employee === null, fn ($q) => $q->whereNull('employee_id'), fn ($q) => $q->where('employee_id', $employee))->first();
            $values = ['reference_number' => $v['reference_number'] ?? null, 'payment_date' => $v['payment_date'] ?? null,
                'amounts_encrypted' => $this->vault->seal(SalaryVault::purpose('statutory_payments.amounts', implode('|', $key)), json_encode($v['amounts'], JSON_THROW_ON_ERROR))];
            if ($old) {
                $this->saveVersion('statutory_payments', $old->id, (int) ($v['version'] ?? 0), $values, $me);
            }
            $id = $old->id ?? $this->db()->table('statutory_payments')->insertGetId($values + $key + ['employee_id' => $employee, 'created_at' => HrisTime::now(), 'created_by' => $me->id]);
            $this->audit->add(['action' => $old ? 'Edit' : 'Add', 'route' => self::PAID[$v['type']], 'record' => implode(' ', $key), 'detail' => $v['employee_no'] ?? null], $me);

            return $this->paidView($this->db()->table('statutory_payments as s')->leftJoin('employees as e', 'e.id', '=', 's.employee_id')->where('s.id', $id)->first(['s.*', 'e.employee_no']));
        }));
    }

    private function paidView(object $s): array
    {
        return ['id' => $s->id, 'version' => $s->version, 'type' => $s->type, 'period' => $s->period, 'registration_code' => $s->registration_code, 'employee_no' => $s->employee_no,
            'reference_number' => $s->reference_number, 'payment_date' => $s->payment_date,
            'amounts' => json_decode($this->vault->open(SalaryVault::purpose('statutory_payments.amounts', "$s->type|$s->period|$s->registration_code"), $s->amounts_encrypted), true)];
    }

    /**
     * A rate changes the payroll of every employee of its scope, so the user must have all those companies (pen test 13-12-2026):
     * Company = that company in the data access; All employees, Business Unit and Business Group = every company.
     */
    private function rateScope(object $me, string $scope, string $code): void
    {
        $s = $this->access->dataScope($me);
        if (! empty($s['all']) || ! array_key_exists('companies', $s) || $s['companies'] === null) {
            return;
        }
        if ($scope === 'Company' && in_array($code, $s['companies'], true)) {
            return;
        }
        throw new HrisStop(403, 'NO_ACCESS', $scope === 'Company' ? 'You have no access to this company.' : 'Only a user with the data of every company may use this scope.');
    }

    private function may(Request $request, string $menu, ?string $button = null): void
    {
        $this->allow($request, $menu, $this->schema->menus($menu)[$button === null ? 'open' : 'edit'], $button);
    }

    /** One change at a time, so two users never make two drafts or two equal rows. */
    private function lockRates(string $name = 'lock.tp_rate'): void
    {
        $key = ['sequence_key' => $name, 'reset_key' => 'all'];
        $this->db()->table('number_sequences')->insertOrIgnore($key + ['last_number' => 0, 'updated_at' => HrisTime::now()]);
        $this->db()->table('number_sequences')->where($key)->lockForUpdate()->first();
    }

    private function rate(int $id): array
    {
        $r = $this->store->query(self::RATE)->where('id', $id)->first();
        $r->fields = $this->store->fields($r);

        return $this->rateView($r);
    }

    private function rateView(object $r): array
    {
        return ['id' => $r->id, 'version' => $r->version, 'status' => $r->status, 'year' => (int) $r->fields['tahun'], 'scope' => $r->fields['scope'] ?? '', 'code' => (string) ($r->fields['scode'] ?? ''),
            'number' => (int) $r->fields['ver'], 'item' => (string) ($r->fields['item'] ?? ''), 'rate' => $r->fields['rate'] ?? null, 'tp' => $r->fields['tp'] ?? null, 'ik' => $r->fields['ik'] ?? null];
    }

    private function loanColumns(): array
    {
        return ['l.*', 't.number', 't.company_code', 't.location_code', 't.department_code', 't.job_level_code', 'e.employee_no', 'e.full_name', 'e.employment_status', 'e.resign_date'];
    }

    private function loanQuery(Request $request)
    {
        return $this->db()->table('employee_loans as l')->join('transactions as t', 't.id', '=', 'l.transaction_id')->join('employees as e', 'e.id', '=', 'l.employee_id')
            ->where('t.status', 'Posted')->whereIn('e.id', $this->scope->employees($this->user($request))->select('employees.id'));
    }

    private function lockLoan(Request $request, int $id): object
    {
        $employee = $this->loanQuery($request)->where('l.id', $id)->value('l.employee_id') ?? throw new HrisStop(404, 'NOT_FOUND', 'This loan is not found.');
        $this->db()->table('employees')->where('id', $employee)->lockForUpdate()->first(['id']);

        return $this->loanQuery($request)->where('l.id', $id)->first($this->loanColumns()) ?? throw new HrisStop(409, 'STATUS', 'This loan is not posted any more.');
    }

    private function notPaid(object $l, string $period): void
    {
        $months = $this->payroll->posted((int) $l->employee_id, $period);
        if ($months) {
            throw new HrisStop(409, 'PAID', 'Payroll '.implode(', ', $months).' is already posted. Unpost that payroll first.');
        }
        // a processed month too (findings 11-12-2026)
        app(\App\Services\Hris\PayrollMonthLock::class)->refuseEmployee((int) $l->employee_id, $period, 'change this loan');
    }

    private function loanView(object $l, string $period): array
    {
        $open = fn (string $c) => $this->vault->open(SalaryVault::purpose('employee_loans.'.$c, $l->employee_id), $l->{$c.'_encrypted'});
        $total = Q::n($open('principal_amount'));
        $monthly = Q::n($open('installment_amount'));
        $left = $l->employment_status !== 'Active' && $l->resign_date ? substr($l->resign_date, 0, 7) : null;
        $at = $left !== null && $left < $period ? $left : $period;
        $tenor = (int) $l->tenor ?: 1;
        $n = max(0, min($tenor, Rules::months($l->first_installment_period, $at) + 1));
        $paid = $l->eliminated_at === null && $n >= $tenor ? $total : Q::min($total, Q::mul($n, $monthly));
        $out = $l->eliminated_at !== null && substr($l->eliminated_at, 0, 7) <= $period ? Q::n(0) : Q::sub($total, $paid);
        // a loan that a THR paid part of (THR Process Entry, Loan; the user, 06-12-2026)
        $pays = LoanSchedule::pays([$l->id => (int) $l->employee_id], $this->vault)[$l->id] ?? [];
        if ($pays !== []) {
            $at2 = LoanSchedule::at(['from' => $l->first_installment_period, 'tenor' => $tenor, 'amount' => $monthly, 'principal' => $total, 'pays' => $pays], $at);
            $n = $at2['n'];
            $out = $l->eliminated_at !== null && substr($l->eliminated_at, 0, 7) <= $period ? Q::n(0) : $at2['left'];
            $paid = Q::sub($total, $out);
        }

        return ['id' => $l->id, 'version' => $l->version, 'number' => $l->number, 'employee_no' => $l->employee_no, 'full_name' => $l->full_name, 'loan_type_code' => $l->loan_type_code,
            'first_installment_period' => $l->first_installment_period, 'tenor' => $l->tenor, 'installments_paid' => $n, 'total' => Q::text($total), 'installment' => Q::text($monthly),
            'paid' => Q::text($paid), 'outstanding' => Q::text($out), 'eliminated_at' => $l->eliminated_at, 'eliminated_amount' => $open('eliminated_amount'),
            'elimination_type' => $l->elimination_type, 'elimination_reason' => $l->elimination_reason];
    }

    /** A posted deduction of that month. It is canceled when the elimination is undone. */
    private function deduct(object $l, string $period, string $amount, object $me): void
    {
        $item = $this->db()->table('master_records')->where('collection', '/komponen_gaji')->whereIn('record_key', ['D01', 'D99'])->orderBy('record_key')->value('record_key')
            ?? throw new HrisStop(422, 'ITEM', 'There is no salary item for this deduction (D01 or D99).');
        $now = HrisTime::now();
        $data = ['periode' => $period, 'kode_komponen_gaji' => $item, 'upah' => $amount, 'deskripsi' => 'Loan elimination '.($l->number ?? '#'.$l->id)];
        $id = $this->db()->table('transactions')->insertGetId(['type' => '/ScreenSalaryAdjustment', 'employee_id' => $l->employee_id, 'request_id' => (string) Str::uuid(),
            'company_code' => $l->company_code, 'location_code' => $l->location_code, 'department_code' => $l->department_code, 'job_level_code' => $l->job_level_code,
            'transaction_date' => $period.'-01', 'period' => $period, 'description' => $data['deskripsi'], 'status' => 'Posted', 'posted_at' => $now, 'posted_by' => $me->id,
            // it only changes together with the elimination
            'is_historical' => true, 'legacy_table' => 'loan_elimination', 'legacy_id' => $l->id.'|'.Str::uuid(),
            'data' => json_encode($this->vault->sealJson($data, SalaryVault::purpose('transactions.data', $l->employee_id), config('hris.salary_fields')), JSON_THROW_ON_ERROR),
            'created_at' => $now, 'created_by' => $me->id]);
        $this->db()->table('transaction_lines')->insert(['transaction_id' => $id, 'line_no' => 1, 'item_code' => $item,
            'amount_encrypted' => $this->vault->seal(SalaryVault::purpose('transaction_lines.amount', $l->employee_id), $amount)]);
    }
}
