<?php

namespace App\Http\Controllers\Hris;

use App\Services\Hris\AccessService;
use App\Services\Hris\AuditService;
use App\Services\Hris\EmployeeDetails;
use App\Services\Hris\EmployeeScope;
use App\Services\Hris\FieldRules;
use App\Services\Hris\HrisTime;
use App\Services\Hris\SchemaService;
use App\Services\Hris\SensitiveData;
use App\Services\Hris\SessionService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Records of an employee with a period: PTKP, KPP, PPh 21 template, BPJS ("kind" is the type) and bank accounts (BANK).
 * Two active records of the same kind never overlap. The salary template and the location are shown here too, but only
 * change through a salary decision and a PCN.
 */
class EmployeeRecordController extends HrisController
{
    private const BANK = 'BANK';

    private const READ_ONLY = ['SALARY_TEMPLATE' => '/current_salary', 'LOCATION' => '/personal_data_center'];

    public function __construct(SessionService $sessions, AuditService $audit, AccessService $access, private EmployeeScope $scope,
        private SchemaService $schema, private FieldRules $rules, private EmployeeDetails $details, private SensitiveData $sensitive)
    {
        parent::__construct($sessions, $audit, $access);
    }

    public function index(Request $request, string $id, string $kind)
    {
        $this->may($request, $kind);
        $row = $this->employee($request, (int) $id);

        return $this->ok($this->records($row->id, $kind)->orderBy('effective_from')->orderBy('id')->get()->map(fn ($r) => $this->view($kind, $r))->all());
    }

    /**
     * The record in force today of several kinds for all employees the user may see (PPh-21 Employee Define,
     * the user, 03-12-2026): {kind: {employee_no: record}}.
     */
    public function current(Request $request)
    {
        // latest=1: also a record that ended (a terminated employee keeps the last one, with its End Date; UAT 09-12-2026)
        $v = $request->validate(['kinds' => ['required', 'string', 'max:200'], 'latest' => ['nullable', 'in:1']]);
        $latest = isset($v['latest']);
        $kinds = array_values(array_unique(array_filter(explode(',', $v['kinds']))));
        $today = substr(HrisTime::now(), 0, 10);
        $out = [];
        foreach ($kinds as $kind) {
            if ($kind === self::BANK) {
                throw new HrisStop(422, 'KIND', 'Bank accounts are read per employee.');
            }
            $this->may($request, $kind);
            $out[$kind] = [];
            $this->db()->table('employee_assignments as a')->join('employees as e', 'e.id', '=', 'a.employee_id')
                ->whereIn('e.id', $this->scope->employees($this->user($request))->select('employees.id'))
                ->where('a.type', $kind)->where('a.is_active', true)
                ->where(fn ($q) => $q->whereNull('a.effective_from')->orWhere('a.effective_from', '<=', $today))
                ->when(! $latest, fn ($w) => $w->where(fn ($q) => $q->whereNull('a.effective_to')->orWhere('a.effective_to', '>=', $today)))
                ->orderBy('a.effective_from')->orderBy('a.id')->get(['a.*', 'e.employee_no'])
                ->each(function ($r) use (&$out, $kind) {
                    $out[$kind][$r->employee_no] = $this->view($kind, $r);
                });
        }

        return $this->ok($out);
    }

    /**
     * All records of one kind of all employees the user may see, one page, newest start first (Employee KPP Changes, UAT
     * 09-12-2026): {total, rows}. Search on the employee ID or name, or the code.
     */
    public function history(Request $request)
    {
        $v = $request->validate(['kind' => ['required', 'string', 'max:50'], 'search' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'between:1,100000'], 'limit' => ['nullable', 'integer', 'between:1,250']]);
        if ($v['kind'] === self::BANK) {
            throw new HrisStop(422, 'KIND', 'Bank accounts are read per employee.');
        }
        $this->may($request, $v['kind']);
        $limit = (int) ($v['limit'] ?? 25);
        $q = $this->db()->table('employee_assignments as a')->join('employees as e', 'e.id', '=', 'a.employee_id')
            ->whereIn('e.id', $this->scope->employees($this->user($request))->select('employees.id'))
            ->where('a.type', $v['kind'])->where('a.is_active', true);
        if (($v['search'] ?? '') !== '') {
            $like = '%'.addcslashes($v['search'], '%_\\').'%';
            $q->where(fn ($w) => $w->where('e.employee_no', 'like', $like)->orWhere('e.full_name', 'like', $like)->orWhere('a.code', 'like', $like));
        }
        $total = (clone $q)->count('a.id');
        $rows = $q->orderByDesc('a.effective_from')->orderByDesc('a.id')->offset(((int) ($v['page'] ?? 1) - 1) * $limit)->limit($limit)
            ->get(['a.*', 'e.employee_no', 'e.full_name', 'e.company_code', 'e.employment_status'])
            ->map(fn ($r) => $this->view($v['kind'], $r) + ['employee_id' => $r->employee_id, 'employee_no' => $r->employee_no, 'full_name' => $r->full_name,
                'company_code' => $r->company_code, 'employment_status' => $r->employment_status])->all();

        return $this->ok(['total' => $total, 'rows' => $rows]);
    }

    /**
     * The record of each month of a year by the rule of the payroll (PayrollData::pick: the last record that starts on or
     * before the last day of the month), with the salary result of that month (UAT 09-12-2026).
     */
    public function months(Request $request, string $id, string $kind)
    {
        $v = $request->validate(['year' => ['required', 'integer', 'between:2000,2100']]);
        if ($kind === self::BANK) {
            throw new HrisStop(422, 'KIND', 'Bank accounts have no months.');
        }
        $this->may($request, $kind);
        $row = $this->employee($request, (int) $id);
        $recs = $this->records($row->id, $kind)->where('is_active', true)->orderBy('effective_from')->orderBy('id')->get()
            ->map(fn ($r) => ['id' => $r->id, 'code' => (string) $r->code, 'from' => $r->effective_from, 'to' => $r->effective_to])->all();
        $year = (string) $v['year'];
        $pay = [];
        foreach ($this->db()->table('payroll_results as r')->join('payroll_runs as p', 'p.id', '=', 'r.run_id')->where('r.employee_id', $row->id)
            ->where('p.type', 'Salary')->whereIn('r.status', ['Processed', 'Posted'])->whereBetween('p.period', [$year.'-01', $year.'-12'])->get(['p.period', 'r.status']) as $r) {
            $pay[$r->period] = ($pay[$r->period] ?? '') === 'Posted' ? 'Posted' : $r->status;
        }
        $out = [];
        for ($m = 1; $m <= 12; $m++) {
            $p = sprintf('%s-%02d', $year, $m);
            $last = (new \DateTimeImmutable($p.'-01'))->format('Y-m-t');
            $r = \App\Services\Hris\Payroll\PayrollData::pick($recs, $last);
            $out[] = ['period' => $p, 'code' => $r['code'] ?? null, 'record_id' => $r['id'] ?? null, 'payroll' => $pay[$p] ?? null];
        }

        return $this->ok($out);
    }

    public function store(Request $request, string $id, string $kind)
    {
        $v = $request->validate(['data' => ['required', 'array', 'max:20']]);
        $this->may($request, $kind, 'Add');
        $me = $this->user($request);

        return $this->ok($this->atomic(function () use ($request, $id, $kind, $v, $me) {
            $e = $this->employee($request, (int) $id, true);
            $cols = $this->columns($e, $kind, $v['data'], null);
            // a processed or posted payroll keeps the data it used (findings 11-12-2026)
            app(\App\Services\Hris\PayrollMonthLock::class)->refuseRecord((int) $e->id, null, $cols, 'add this record');
            $new = $this->db()->table($this->table($kind))->insertGetId($cols + ['employee_id' => $e->id, 'is_active' => true, 'created_at' => HrisTime::now(), 'created_by' => $me->id]
                + ($kind === self::BANK ? [] : ['type' => $kind]));
            $view = $this->view($kind, $this->records($e->id, $kind)->where('id', $new)->first());
            $this->log($me, 'Add', $kind, $e->employee_no, null, $view);

            return $view;
        }), 201);
    }

    /** With is_active = false the record does not count any more; it stays in the database. */
    public function update(Request $request, string $id, string $kind, string $record)
    {
        $v = $request->validate(['version' => ['required', 'integer', 'min:1'], 'is_active' => ['required', 'boolean'], 'data' => ['present', 'array', 'max:20']]);
        $this->may($request, $kind, 'Edit');
        $me = $this->user($request);

        return $this->ok($this->atomic(function () use ($request, $id, $kind, $record, $v, $me) {
            $e = $this->employee($request, (int) $id, true);
            $old = $this->record($e->id, $kind, (int) $record);
            if (! $v['is_active'] && $v['data']) {
                throw new HrisStop(422, 'DATA', 'Do not change the data of a record that you remove.');
            }
            $save = $v['is_active'] ? $this->columns($e, $kind, $v['data'], $old) + ['is_active' => true] : ['is_active' => false];
            app(\App\Services\Hris\PayrollMonthLock::class)->refuseRecord((int) $e->id, (array) $old, $save, $v['is_active'] ? 'change this record' : 'remove this record');
            $this->saveVersion($this->table($kind), $old->id, $v['version'], $save, $me);
            $new = $this->record($e->id, $kind, $old->id);
            $before = $this->view($kind, $old);
            $after = $this->view($kind, $new);
            $secret = $this->secret($kind).'_hash';
            $this->log($me, $v['is_active'] ? 'Edit' : 'Delete', $kind, $e->employee_no, $before, $after,
                property_exists($old, $secret) && $old->{$secret} !== $new->{$secret} ? 'The number was changed' : null);

            return $after;
        }));
    }

    /**
     * Deletes a bank account that was entered by mistake (UAT 11-12-2026: Delete in Employee Bank Account). The row is marked
     * deleted and inactive (the application account may not remove rows of this table) and no list shows it any more. The
     * payments keep their own copy of the account, so a paid salary does not change; a transfer that is prepared and not paid
     * yet with this account stops the delete. Only bank accounts: the other records stay in the history (Remove).
     */
    public function destroy(Request $request, string $id, string $kind, string $record)
    {
        $v = $request->validate(['version' => ['required', 'integer', 'min:1']]);
        if ($kind !== self::BANK) {
            throw new HrisStop(409, 'READ_ONLY', 'Only a bank account can be deleted. Remove the record instead: it stays in the history.');
        }
        $this->may($request, $kind, 'Delete');
        $me = $this->user($request);

        return $this->ok($this->atomic(function () use ($request, $id, $kind, $record, $v, $me) {
            $e = $this->employee($request, (int) $id, true);
            $old = $this->record($e->id, $kind, (int) $record);
            $prepared = $old->account_hash !== null && $this->db()->table('payroll_payments as p')->join('payroll_results as r', 'r.id', '=', 'p.result_id')
                ->where('r.employee_id', $e->id)->where('p.status', 'Prepared')->where('p.account_hash', $old->account_hash)->exists();
            if ($prepared) {
                throw new HrisStop(409, 'IN_USE', 'A prepared transfer uses this account. Confirm or cancel that transfer first, or make the account inactive.');
            }
            app(\App\Services\Hris\PayrollMonthLock::class)->refuseRecord((int) $e->id, (array) $old, ['is_active' => false], 'delete this record');
            $before = $this->view($kind, $old);
            $this->saveVersion($this->table($kind), $old->id, $v['version'], ['is_active' => false, 'deleted_at' => HrisTime::now(), 'deleted_by' => $me->id], $me);
            $this->log($me, 'Delete', $kind, $e->employee_no, $before, null, 'Deleted');

            return ['deleted' => true];
        }));
    }

    /** Shows an account or member number. It is written in the audit. */
    public function reveal(Request $request, string $id, string $kind, string $record)
    {
        $this->may($request, $kind, 'Edit');
        $me = $this->user($request);

        return $this->ok($this->atomic(function () use ($request, $id, $kind, $record, $me) {
            $e = $this->employee($request, (int) $id, true);
            $r = $this->record($e->id, $kind, (int) $record);
            $this->log($me, 'Show Number', $kind, $e->employee_no, null, null, '#'.$r->id);

            return ['value' => $this->sensitive->open($this->purpose($kind), $r->{$this->secret($kind).'_encrypted'})];
        }));
    }

    private function may(Request $request, string $kind, ?string $button = null): void
    {
        $menu = $kind === self::BANK ? config('hris_new_employee.bank_menu') : config("hris_new_employee.assignments.$kind.menu");
        if ($menu === null && isset(self::READ_ONLY[$kind])) {
            if ($button !== null) {
                throw new HrisStop(409, 'READ_ONLY', 'This changes with a salary decision or a PCN.');
            }
            $menu = self::READ_ONLY[$kind];
        }
        if ($menu === null) {
            throw new HrisStop(404, 'NOT_FOUND', 'This kind of record is not known.');
        }
        $this->allow($request, $menu, $this->schema->menus($menu)[$button === null ? 'open' : 'edit'], $button);
    }

    private function columns(object $e, string $kind, array $in, ?object $old): array
    {
        $fields = $this->fieldsOf($kind) + config('hris_new_employee.period');
        $secret = $this->secret($kind);
        $known = [];
        foreach ($old ? array_keys($fields) : [] as $k) {
            $known[$k] = match (true) {
                $k === $secret => $old->{$secret.'_encrypted'},
                $k === 'is_member' => $old->is_member === null ? '' : ($old->is_member ? 'Yes' : 'No'),
                default => $old->{$k},
            };
        }
        $data = $this->rules->check($fields, $in, $known);
        $number = ! array_key_exists($secret, $data) ? $known[$secret] ?? null : ($data[$secret] === '' ? null : $data[$secret]);
        $errors = [];
        if ($data['effective_to'] !== '' && $data['effective_to'] < $data['effective_from']) {
            $errors['effective_to'] = 'The end date is before the start date.';
        }
        if ($kind === self::BANK && $data['account_type'] === 'TAB') {
            foreach (['bank_code' => $data['bank_code'], 'account' => $number, 'account_holder' => $data['account_holder']] as $k => $x) {
                if ($x === null || $x === '') {
                    $errors[$k] = 'This field is required.';
                }
            }
        }
        if ($kind === 'BPJS_HEALTH' && ($data['is_member'] === 'No') !== ($data['reason_code'] !== '')) {
            $errors['reason_code'] = $data['is_member'] === 'No' ? 'Choose why the employee is not registered.' : 'Only for an employee who is not registered.';
        }
        if (($data['is_member'] ?? '') === 'No' && $number !== null) {
            $errors['member_no'] = 'Leave this empty for an employee who is not registered.';
        }
        // the employee is locked, so nobody adds another period now
        $end = $data['effective_to'] === '' ? '9999-12-31' : $data['effective_to'];
        // a new record ends the one that runs then on the day before (the user, 05-12-2026: the old one becomes inactive by itself);
        // a bank account is ended by hand
        if (! $old && $kind !== self::BANK && ! $errors && $data['effective_from'] !== '') {
            $run = $this->records($e->id, $kind)->where('is_active', true)->where('effective_from', '<', $data['effective_from'])
                ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $data['effective_from']))->lockForUpdate()->get();
            if (count($run) === 1) {
                $prev = $run[0];
                $close = (new \DateTimeImmutable($data['effective_from']))->modify('-1 day')->format('Y-m-d');
                if ($data['effective_to'] === '' && $prev->effective_to !== null) {
                    $data['effective_to'] = $prev->effective_to;
                    $end = $prev->effective_to;
                }
                $this->db()->table($this->table($kind))->where('id', $prev->id)->update(['effective_to' => $close, 'version' => $prev->version + 1,
                    'updated_at' => HrisTime::now(), 'updated_by' => $this->user(request())->id]);
                $this->log($this->user(request()), 'Edit', $kind, $e->employee_no, ['id' => $prev->id, 'effective_to' => $prev->effective_to], ['id' => $prev->id, 'effective_to' => $close],
                    'Ended by the new record from '.$data['effective_from']);
            }
        }
        $overlap = $this->records($e->id, $kind)->where('is_active', true)->when($old, fn ($q) => $q->where('id', '<>', $old->id))->where('effective_from', '<=', $end)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $data['effective_from']))->lockForUpdate()->value('effective_from');
        if ($overlap !== null) {
            $errors['effective_from'] = "This period overlaps the record from $overlap. Fill the end date of that record first.";
        }
        if ($errors) {
            throw ValidationException::withMessages(array_map(fn ($m) => [$m], $errors));
        }
        $cols = array_map(fn ($x) => $x === '' ? null : $x, array_diff_key($data, [$secret => 1]));
        if (array_key_exists('is_member', $cols)) {
            $cols['is_member'] = $data['is_member'] === 'Yes';
        }

        return $cols + (array_key_exists($secret, $data) ? $this->details->sealed($secret, $this->purpose($kind), $data[$secret]) : []);
    }

    private function view(string $kind, object $r): array
    {
        $out = ['id' => $r->id, 'version' => $r->version, 'is_active' => (bool) $r->is_active, 'effective_from' => $r->effective_from, 'effective_to' => $r->effective_to,
            'source_transaction_id' => $r->source_transaction_id];
        $secret = $this->secret($kind);
        foreach (isset(self::READ_ONLY[$kind]) ? ['code'] : array_keys($this->fieldsOf($kind)) as $k) {
            $out[$k] = match (true) {
                // whole when the screen reads (decision of the user, 03-12-2026); masked in what a change writes in the audit
                $k === $secret => request()->isMethod('GET') ? $this->sensitive->open($this->purpose($kind), $r->{$secret.'_encrypted'}) : SensitiveData::mask($r->{$secret.'_last4'}, $r->{$secret.'_encrypted'} !== null),
                $k === 'is_member' => $r->is_member === null ? null : ($r->is_member ? 'Yes' : 'No'),
                default => $r->{$k},
            };
        }

        return $out;
    }

    private function fieldsOf(string $kind): array
    {
        return $kind === self::BANK ? config('hris_new_employee.bank') : config("hris_new_employee.assignments.$kind.fields");
    }

    private function table(string $kind): string
    {
        return $kind === self::BANK ? 'employee_bank_accounts' : 'employee_assignments';
    }

    private function secret(string $kind): string
    {
        return $kind === self::BANK ? 'account' : 'member_no';
    }

    private function purpose(string $kind): string
    {
        return $kind === self::BANK ? 'employee:bank_account' : 'employee:'.$kind;
    }

    private function records(int $employee, string $kind)
    {
        return $this->db()->table($this->table($kind))->where('employee_id', $employee)->when($kind !== self::BANK, fn ($q) => $q->where('type', $kind), fn ($q) => $q->whereNull('deleted_at'));
    }

    private function record(int $employee, string $kind, int $id): object
    {
        return $this->records($employee, $kind)->where('id', $id)->lockForUpdate()->first() ?? throw new HrisStop(404, 'NOT_FOUND', 'This record is not found.');
    }

    private function employee(Request $request, int $id, bool $lock = false): object
    {
        $q = $this->scope->employees($this->user($request))->where('employees.id', $id);

        return ($lock ? $q->lockForUpdate() : $q)->first(['employees.*']) ?? throw new HrisStop(404, 'NOT_FOUND', 'This employee is not found.');
    }

    private function log(object $me, string $action, string $kind, string $employeeNo, ?array $before, ?array $after, ?string $detail = null): void
    {
        $this->audit->add(['action' => $action, 'route' => config('hris_employee.menu'), 'record' => $employeeNo, 'before' => $before, 'after' => $after,
            'detail' => $kind.($detail === null ? '' : ': '.$detail)], $me);
    }
}
