<?php

namespace App\Http\Controllers\Hris;

use App\Services\Hris\AccessService;
use App\Services\Hris\AuditService;
use App\Services\Hris\EmployeeScope;
use App\Services\Hris\HrisTime;
use App\Services\Hris\Payroll\Q;
use App\Services\Hris\PayrollMonthLock;
use App\Services\Hris\PolicyService;
use App\Services\Hris\SalaryService;
use App\Services\Hris\SalaryVault;
use App\Services\Hris\SchemaService;
use App\Services\Hris\SessionService;
use App\Services\Hris\Transactions\SalaryDecisionModule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Mass Salary Changes (the user, 11-12-2026): one SK for more than one employee with the same decision date, effective date and
 * description. The header is one row of transactions without an employee; the employees are in transaction_employees and every
 * new amount is a transaction line with its employee. The SK number and the dates are stored once. The rights, the numbering
 * and the posting policy are those of Individual Salary Changes; payroll, the current salary and the letters read it as an SK of
 * each of its employees. Approve and Post are for the whole SK; the payroll lock is checked for every employee.
 */
class MassSalaryController extends HrisController
{
    public const TYPE = SalaryService::MASS;

    private const SK = SalaryService::TYPE;

    private const ACTIONS = ['approve' => ['Approve', 'Open', 'Approved'], 'unapprove' => ['Approve', 'Approved', 'Open'], 'post' => ['Post', 'Approved', 'Posted'],
        'unpost' => ['Post', 'Posted', 'Approved'], 'cancel' => ['Cancel', 'Open', 'Canceled']];

    public function __construct(SessionService $sessions, AuditService $audit, AccessService $access, private EmployeeScope $scope, private SchemaService $schema,
        private PolicyService $policies, private SalaryVault $vault, private SalaryService $salary, private PayrollMonthLock $lock)
    {
        parent::__construct($sessions, $audit, $access);
    }

    private function menus(): array
    {
        return $this->schema->transaction(self::SK)['menus'];
    }

    /** The SKs with at least one employee the user may see, newest first. */
    public function index(Request $request): JsonResponse
    {
        $this->allow($request, self::TYPE, $this->menus()['open']);
        $me = $this->user($request);
        $mine = $this->db()->table('transaction_employees')->whereIn('employee_id', $this->scope->employees($me)->select('employees.id'))->select('transaction_id');
        $rows = $this->db()->table('transactions as t')->where('t.type', self::TYPE)->where('t.status', '<>', 'Deleted')->whereIn('t.id', $mine)
            ->leftJoin('users as c', 'c.id', '=', 't.created_by')->orderByDesc('t.id')
            ->get(['t.id', 't.number', 't.transaction_date', 't.effective_date', 't.description', 't.status', 't.version', 't.created_at', 'c.name as created_by_name']);
        $count = $this->db()->table('transaction_employees')->whereIn('transaction_id', $rows->pluck('id'))->groupBy('transaction_id')->selectRaw('transaction_id, COUNT(*) n')->pluck('n', 'transaction_id');

        return $this->ok($rows->map(fn ($r) => (array) $r + ['employees' => (int) ($count[$r->id] ?? 0)])->values());
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $this->allow($request, self::TYPE, $this->menus()['open']);

        return $this->ok($this->view($this->header((int) $id), $this->user($request)));
    }

    public function store(Request $request): JsonResponse
    {
        $this->allow($request, self::TYPE, $this->menus()['edit'], 'Add');
        $v = $this->input($request, true);
        $me = $this->user($request);

        return $this->ok($this->atomic(function () use ($v, $me) {
            $old = $this->db()->table('transactions')->where('request_id', $v['request_id'])->lockForUpdate()->first(['id', 'type', 'created_by']);
            if ($old) {
                if ($old->type !== self::TYPE || (int) $old->created_by !== (int) $me->id) {
                    throw new HrisStop(409, 'REQUEST_USED', 'This request was already used. Reload the page and try again.');
                }

                return $this->view($this->header((int) $old->id), $me);
            }
            $list = $this->checked($v, $me, null);
            $number = $this->number($v['number'] ?? null, $v['decision_date']);
            $id = $this->db()->table('transactions')->insertGetId(['type' => self::TYPE, 'number' => $number, 'employee_id' => null, 'transaction_date' => $v['decision_date'],
                'effective_date' => $v['effective_date'], 'description' => $v['description'], 'status' => 'Open', 'is_historical' => false, 'data' => '{}',
                'request_id' => $v['request_id'], 'version' => 1, 'created_at' => HrisTime::now(), 'created_by' => $me->id]);
            $this->saveEmployees($id, $list, $v['effective_date'], $me);
            $view = $this->view($this->header($id), $me);
            $this->log($me, 'Add', $view);
            if ($this->policies->postsOnSave('pay', 'post_sk')) {
                $view = $this->step($id, 'approve', $view['version'], null, $me, 'Approved on save (policy: no approval)');
            }

            return $view;
        }));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $this->allow($request, self::TYPE, $this->menus()['edit'], 'Edit');
        $v = $this->input($request, false) + $request->validate(['version' => ['required', 'integer', 'min:1']]);
        $me = $this->user($request);

        return $this->ok($this->atomic(function () use ($id, $v, $me) {
            $row = $this->header((int) $id, true);
            $this->needStatus($row, 'Open');
            $this->inScope($row, $me);
            $list = $this->checked($v, $me, $row->id);
            $this->saveVersion('transactions', $row->id, (int) $v['version'], ['transaction_date' => $v['decision_date'], 'effective_date' => $v['effective_date'],
                'description' => $v['description']], $me);
            $this->db()->table('transaction_lines')->where('transaction_id', $row->id)->delete();
            $this->db()->table('transaction_employees')->where('transaction_id', $row->id)->delete();
            $this->saveEmployees($row->id, $list, $v['effective_date'], $me);
            $view = $this->view($this->header($row->id), $me);
            $this->log($me, 'Edit', $view);

            return $view;
        }));
    }

    public function action(Request $request, string $id, string $action): JsonResponse
    {
        $a = self::ACTIONS[$action] ?? throw new HrisStop(404, 'NOT_FOUND', 'This action is not found.');
        $v = $request->validate(['version' => ['required', 'integer', 'min:1'], 'reason' => [$action === 'cancel' ? 'required' : 'nullable', 'string', 'max:1000']]);
        $this->allow($request, self::TYPE, $this->menus()['edit'], $a[0]);
        $me = $this->user($request);

        return $this->ok($this->atomic(fn () => $this->step((int) $id, $action, (int) $v['version'], $v['reason'] ?? null, $me)));
    }

    /** One step of the status of the whole SK. */
    private function step(int $id, string $action, int $version, ?string $reason, object $me, ?string $note = null): array
    {
        [, $from, $to] = self::ACTIONS[$action];
        $row = $this->header($id, true);
        $this->needStatus($row, $from);
        $this->inScope($row, $me);
        if ((int) $row->version !== $version) {
            throw new HrisStop(409, 'CHANGED', 'Someone else changed this record. Reload it and try again.');
        }
        $alsoPost = $action === 'approve' && ! $this->policies->postsSeparately('pay', 'post_sk');
        $now = HrisTime::now();
        $values = ['status' => $alsoPost ? 'Posted' : $to];
        if (in_array($action, ['approve', 'post'], true)) {
            if ($row->effective_date > HrisTime::today()) {
                throw new HrisStop(409, 'NOT_DUE', "This salary decision is effective on $row->effective_date. It can be approved and posted from that date on.");
            }
            // the masters and the employees can have changed after it was saved
            $this->checked($this->asInput($row), $me, $row->id);
        }
        if ($alsoPost || in_array($action, ['post', 'unpost'], true)) {
            // a processed or posted payroll keeps its data: unpost and ungenerate it first (findings 11-12-2026)
            $bad = [];
            foreach ($this->employeesOf($row->id) as $e) {
                $why = $this->lock->message($this->lock->employee((int) $e->employee_id, substr((string) $row->effective_date, 0, 7)), ($action === 'unpost' ? 'unpost' : 'post').' this Mass Salary Changes');
                if ($why !== null) {
                    $bad[] = $e->employee_no.': '.$why;
                }
            }
            if ($bad) {
                throw new HrisStop(409, 'PAYROLL_PROCESSED', implode(' ', array_slice($bad, 0, 5)).(count($bad) > 5 ? ' … and '.(count($bad) - 5).' more.' : ''));
            }
        }
        $values += match ($action) {
            'approve' => ['approved_at' => $now, 'approved_by' => $me->id] + ($alsoPost ? ['posted_at' => $now, 'posted_by' => $me->id] : []),
            'unapprove' => ['approved_at' => null, 'approved_by' => null],
            'post' => ['posted_at' => $now, 'posted_by' => $me->id],
            'unpost' => ['posted_at' => null, 'posted_by' => null],
            'cancel' => ['canceled_at' => $now, 'canceled_by' => $me->id, 'cancel_reason' => $reason],
        };
        $this->saveVersion('transactions', $row->id, $version, $values, $me);
        $view = $this->view($this->header($row->id), $me);
        $this->log($me, ucfirst($action), $view, $note ?? $reason);
        if ($alsoPost) {
            $this->log($me, 'Post', $view, 'Posted by the approval (policy)');
        }

        return $view;
    }

    /** @return array the header fields and the employees with their items (code => amount; the basic salary has its code too) */
    private function input(Request $request, bool $new): array
    {
        return $request->validate([
            'request_id' => [$new ? 'required' : 'nullable', 'uuid'],
            'number' => ['nullable', 'string', 'max:40', 'regex:~^[A-Za-z0-9/._-]+$~'],
            'decision_date' => ['required', 'date_format:Y-m-d'],
            'effective_date' => ['required', 'date_format:Y-m-d'],
            'description' => ['required', 'string', 'max:1000'],
            'employees' => ['required', 'array', 'min:1', 'max:5000'],
            'employees.*.employee_no' => ['required', 'string', 'max:30'],
            'employees.*.items' => ['required', 'array', 'min:1', 'max:200'],
            'employees.*.items.*' => ['required', 'regex:/^\d{1,13}(\.\d{1,2})?$/'],
        ], ['employees.*.items.*.regex' => 'An amount is not a number of 0 or more.', 'description.required' => 'Description is required: the employees of one SK share it.']);
    }

    /**
     * Every employee: in the data scope, working on the effective date, once in the SK, not in another salary decision of the
     * same effective date, and only items that a salary decision may set (as Individual Salary Changes).
     *
     * @return array<int, array{no:string, items:array<string,string>}> employee id => items
     */
    private function checked(array $v, object $me, ?int $id): array
    {
        $nos = array_map(fn ($e) => (string) $e['employee_no'], $v['employees']);
        $dup = array_keys(array_filter(array_count_values($nos), fn ($n) => $n > 1));
        if ($dup) {
            throw new HrisStop(422, 'EMPLOYEE', 'Employee '.implode(', ', $dup).' is in the list more than once. One employee has one set of amounts in an SK.');
        }
        $emps = $this->scope->employees($me)->whereIn('employees.employee_no', $nos)->get(['employees.id', 'employees.employee_no', 'employees.join_date', 'employees.resign_date'])->keyBy('employee_no');
        $date = $v['effective_date'];
        $basic = config('hris.basic_items');
        $items = app(SalaryDecisionModule::class);
        $bad = [];
        $out = [];
        foreach ($v['employees'] as $e) {
            $no = (string) $e['employee_no'];
            $row = $emps[$no] ?? null;
            if ($row === null) {
                $bad[] = "$no: not found or not in your data scope";

                continue;
            }
            if ($row->join_date !== null && $date < $row->join_date) {
                $bad[] = "$no: the effective date is before the join date";
            }
            if ($row->resign_date !== null && $row->resign_date < $date) {
                $bad[] = "$no: resigned before the effective date";
            }
            foreach (array_keys($e['items']) as $code) {
                $code = (string) $code;
                if (! in_array($code, $basic, true) && ($why = $items->itemProblem($code, $date)) !== null) {
                    $bad[] = "$no: $code $why";
                }
            }
            $out[(int) $row->id] = ['no' => $no, 'items' => array_map(fn ($x) => Q::text(Q::n((string) $x)), $e['items'])];
        }
        if ($out) {
            $ids = array_keys($out);
            foreach ($this->db()->table('transactions')->where('type', self::SK)->whereIn('employee_id', $ids)->where('effective_date', $date)->whereNotIn('status', ['Canceled', 'Deleted'])
                ->lockForUpdate()->get(['employee_id', 'number']) as $t) {
                $bad[] = $out[$t->employee_id]['no'].": already has the Individual Salary Change $t->number of this effective date";
            }
            foreach ($this->db()->table('transaction_employees as m')->join('transactions as t', 't.id', '=', 'm.transaction_id')->where('t.type', self::TYPE)->whereIn('m.employee_id', $ids)
                ->where('t.effective_date', $date)->whereNotIn('t.status', ['Canceled', 'Deleted'])->when($id, fn ($q) => $q->where('t.id', '<>', $id))->lockForUpdate()->get(['m.employee_id', 't.number']) as $t) {
                $bad[] = $out[$t->employee_id]['no'].": already in Mass Salary Changes $t->number of this effective date";
            }
        }
        if ($bad) {
            throw new HrisStop(422, 'EMPLOYEES', implode('; ', array_slice($bad, 0, 10)).(count($bad) > 10 ? '; … and '.(count($bad) - 10).' more' : '').'.');
        }

        return $out;
    }

    /** The employees and the lines, with the amount in force the day before (shown as Current). */
    private function saveEmployees(int $id, array $list, string $date, object $me): void
    {
        $before = $this->salary->all(array_keys($list), date('Y-m-d', strtotime($date.' -1 day')), $id);
        $basic = config('hris.basic_items');
        $n = 0;
        foreach ($list as $employee => $e) {
            $this->db()->table('transaction_employees')->insert(['transaction_id' => $id, 'employee_id' => $employee, 'created_at' => HrisTime::now(), 'created_by' => $me->id]);
            $seal = fn (?string $x) => $this->vault->seal(SalaryVault::purpose('transaction_lines.amount', $employee), $x);
            $sealOld = fn (?string $x) => $this->vault->seal(SalaryVault::purpose('transaction_lines.previous_amount', $employee), $x);
            foreach ($e['items'] as $code => $amount) {
                $old = in_array((string) $code, $basic, true) ? ($before[$employee]['basic'] ?? null) : ($before[$employee]['items'][$code] ?? null);
                $this->db()->table('transaction_lines')->insert(['transaction_id' => $id, 'employee_id' => $employee, 'line_no' => ++$n, 'item_code' => (string) $code,
                    'amount_encrypted' => $seal($amount), 'previous_amount_encrypted' => $sealOld($old)]);
            }
        }
    }

    private function number(?string $typed, string $date): string
    {
        if (($this->policies->numbering('pay', 'sk')['method'] ?? 'Automatic') !== 'Manual') {
            return $this->policies->nextNumber('pay', 'sk', self::TYPE, $date);
        }
        $typed = trim((string) $typed);
        if ($typed === '') {
            throw new HrisStop(422, 'NUMBER', 'Enter the SK number: the numbering of salary decisions is Manual (Personnel Policy › Numbering).');
        }
        if ($this->db()->table('transactions')->whereIn('type', [self::TYPE, self::SK])->where('number', $typed)->lockForUpdate()->exists()) {
            throw new HrisStop(422, 'NUMBER', "SK number $typed is already used.");
        }

        return $typed;
    }

    private function header(int $id, bool $lock = false): object
    {
        $q = $this->db()->table('transactions')->where('id', $id)->where('type', self::TYPE)->where('status', '<>', 'Deleted');

        return ($lock ? $q->lockForUpdate() : $q)->first() ?? throw new HrisStop(404, 'NOT_FOUND', 'This Mass Salary Changes is not found.');
    }

    private function needStatus(object $row, string $status): void
    {
        if ($row->status !== $status) {
            throw new HrisStop(409, 'STATUS', "This Mass Salary Changes is {$row->status}. This action needs the status $status.");
        }
    }

    /** A change of the SK changes the salary of all its employees: the user must see every one of them. */
    private function inScope(object $row, object $me): void
    {
        $all = $this->db()->table('transaction_employees')->where('transaction_id', $row->id)->count();
        $mine = $this->db()->table('transaction_employees')->where('transaction_id', $row->id)->whereIn('employee_id', $this->scope->employees($me)->select('employees.id'))->count();
        if ($mine < $all) {
            throw new HrisStop(403, 'NO_ACCESS', 'This SK has employees outside your data scope. Ask a user who may see all of them.');
        }
    }

    private function employeesOf(int $id)
    {
        return $this->db()->table('transaction_employees as m')->join('employees as e', 'e.id', '=', 'm.employee_id')->where('m.transaction_id', $id)
            ->orderBy('e.employee_no')->get(['m.employee_id', 'e.employee_no', 'e.full_name']);
    }

    /** The saved SK in the form of the input, to check it again on Approve and Post. */
    private function asInput(object $row): array
    {
        $by = [];
        foreach ($this->db()->table('transaction_lines')->where('transaction_id', $row->id)->orderBy('line_no')->get(['employee_id', 'item_code', 'amount_encrypted']) as $l) {
            $by[$l->employee_id][$l->item_code] = (string) $this->vault->open(SalaryVault::purpose('transaction_lines.amount', (int) $l->employee_id), $l->amount_encrypted);
        }
        $out = [];
        foreach ($this->employeesOf($row->id) as $e) {
            $out[] = ['employee_no' => $e->employee_no, 'items' => $by[$e->employee_id] ?? []];
        }

        return ['decision_date' => (string) $row->transaction_date, 'effective_date' => (string) $row->effective_date, 'description' => (string) $row->description, 'employees' => $out];
    }

    /** The SK with the employees the user may see: their items with Current (before) and Proposed (new). */
    private function view(object $row, object $me): array
    {
        $visible = $this->scope->employees($me)->whereIn('employees.id', $this->db()->table('transaction_employees')->where('transaction_id', $row->id)->select('employee_id'))->pluck('employees.id')->flip();
        $lines = [];
        foreach ($this->db()->table('transaction_lines')->where('transaction_id', $row->id)->orderBy('line_no')->get() as $l) {
            if (! isset($visible[$l->employee_id])) {
                continue;
            }
            $open = fn (string $c) => $this->vault->open(SalaryVault::purpose('transaction_lines.'.$c, (int) $l->employee_id), $l->{$c.'_encrypted'});
            $lines[$l->employee_id][] = ['item_code' => $l->item_code, 'previous_amount' => $open('previous_amount'), 'amount' => $open('amount')];
        }
        $emps = [];
        $all = 0;
        foreach ($this->employeesOf($row->id) as $e) {
            $all++;
            if (isset($visible[$e->employee_id])) {
                $emps[] = ['employee_no' => $e->employee_no, 'full_name' => $e->full_name, 'items' => $lines[$e->employee_id] ?? []];
            }
        }
        $name = fn (?int $u) => $u ? $this->db()->table('users')->where('id', $u)->value('name') : null;

        return ['id' => (int) $row->id, 'type' => self::TYPE, 'number' => $row->number, 'decision_date' => $row->transaction_date, 'effective_date' => $row->effective_date,
            'description' => $row->description, 'status' => $row->status, 'version' => (int) $row->version, 'cancel_reason' => $row->cancel_reason,
            'created_at' => $row->created_at, 'created_by_name' => $name($row->created_by), 'approved_by_name' => $name($row->approved_by), 'posted_by_name' => $name($row->posted_by),
            'employee_count' => $all, 'employees' => $emps];
    }

    private function log(object $me, string $action, array $view, ?string $reason = null): void
    {
        $nos = array_column($view['employees'], 'employee_no');
        $this->audit->add(['action' => $action, 'route' => self::TYPE, 'record' => (string) ($view['number'] ?? $view['id']),
            'detail' => $view['employee_count'].' employee(s): '.implode(', ', array_slice($nos, 0, 50)).(count($nos) > 50 ? ' …' : '').($reason ? ' · '.$reason : '')], $me);
    }
}
