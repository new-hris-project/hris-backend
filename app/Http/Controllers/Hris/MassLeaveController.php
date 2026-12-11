<?php

namespace App\Http\Controllers\Hris;

use App\Services\Hris\AccessService;
use App\Services\Hris\AuditService;
use App\Services\Hris\EmployeeScope;
use App\Services\Hris\HrisTime;
use App\Services\Hris\LeaveService;
use App\Services\Hris\PolicyService;
use App\Services\Hris\SchemaService;
use App\Services\Hris\SessionService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Mass Leave (Cuti Bersama), as in the vendor HRIS (the user, 04-12-2026). A work day is given; Check lists the active
 * employees of the company (or all) with their annual leave balance of that year, and Post takes one day from each of them.
 * An employee who is already on annual leave that day, or who joined later, is left out. An employee without enough
 * balance is left out or gets a negative balance, as the user chooses. Cancel gives the day back to everyone.
 */
class MassLeaveController extends HrisController
{
    private const MENU = '/ess_mass_leave';

    public function __construct(SessionService $sessions, AuditService $audit, AccessService $access, private EmployeeScope $scope, private SchemaService $schema,
        private LeaveService $leave, private PolicyService $policies)
    {
        parent::__construct($sessions, $audit, $access);
    }

    private function retired(): void
    {
        throw new HrisStop(410, 'MASS_LEAVE_ESS', 'Mass leave is set up in ESS now, so the mobile app sees it: use Mass Leave (Cuti Bersama).');
    }

    public function index(Request $request)
    {
        $this->may($request);

        return $this->ok($this->db()->table('mass_leaves')->orderByDesc('leave_date')->orderByDesc('id')->limit(500)->get()->map(fn ($r) => $this->view($r))->all());
    }

    /** The employees that Post would take a day from, without saving anything. */
    public function check(Request $request)
    {
        $this->may($request, 'Add');
        $this->retired();
    }

    public function store(Request $request)
    {
        $this->may($request, 'Add');
        $this->retired();
        $v = $this->valid($request) + $request->validate(['short' => ['required', 'in:Skip,Deduct']]);
        $me = $this->user($request);

        return $this->ok($this->atomic(function () use ($v, $me) {
            $rows = $this->rows($me, $v, true);
            $take = array_values(array_filter($rows, fn ($r) => $r['take'] && ($v['short'] === 'Deduct' || ! $r['short'])));
            if (! $take) {
                throw new HrisStop(422, 'NOBODY', 'No employee gets this mass leave.');
            }
            $year = (int) substr($v['leave_date'], 0, 4);
            $number = $this->policies->next('lv', 'ml', $v['leave_date'], fn ($n) => $this->db()->table('mass_leaves')->where('number', $n)->exists());
            $id = $this->db()->table('mass_leaves')->insertGetId(['number' => $number, 'leave_date' => $v['leave_date'], 'entitlement_year' => $year, 'description' => $v['description'],
                'company_code' => $v['company_code'] ?? null, 'status' => 'Posted', 'employees' => count($take), 'skipped' => count($rows) - count($take),
                'created_at' => HrisTime::now(), 'created_by' => $me->id]);
            foreach ($take as $r) {
                $this->leave->add($me, $r['id'], $year, 'Taken', '-1', ['date_from' => $v['leave_date'], 'date_to' => $v['leave_date'], 'mass_leave_id' => $id,
                    'description' => 'Mass leave '.$number.': '.$v['description']]);
            }
            $view = $this->view($this->db()->table('mass_leaves')->where('id', $id)->first());
            $this->audit->add(['action' => 'Post', 'route' => self::MENU, 'record' => $number.' '.$v['leave_date'], 'detail' => count($take).' employee(s); without enough balance: '.$v['short']], $me);

            return $view;
        }), 201);
    }

    public function cancel(Request $request, string $id)
    {
        $v = $request->validate(['version' => ['required', 'integer', 'min:1'], 'reason' => ['required', 'string', 'max:500']]);
        $this->may($request, 'Unpost');
        $me = $this->user($request);

        return $this->ok($this->atomic(function () use ($id, $v, $me) {
            $row = $this->db()->table('mass_leaves')->where('id', (int) $id)->lockForUpdate()->first() ?? throw new HrisStop(404, 'NOT_FOUND', 'This mass leave is not found.');
            if ($row->status !== 'Posted') {
                throw new HrisStop(409, 'STATUS', 'This mass leave is already canceled.');
            }
            $entries = $this->db()->table('leave_entries as l')->where('l.mass_leave_id', $row->id)->where('l.kind', 'Taken')
                ->whereNotExists(fn ($q) => $q->from('leave_entries as r')->whereColumn('r.reversal_of_id', 'l.id'))->pluck('l.id');
            foreach ($entries as $entry) {
                $this->leave->reverse($me, $entry);
            }
            $this->saveVersion('mass_leaves', $row->id, $v['version'], ['status' => 'Canceled', 'cancel_reason' => $v['reason'], 'canceled_at' => HrisTime::now(), 'canceled_by' => $me->id], $me);
            $this->audit->add(['action' => 'Cancel', 'route' => self::MENU, 'record' => $row->number.' '.$row->leave_date, 'detail' => count($entries).' day(s) given back: '.$v['reason']], $me);

            return $this->view($this->db()->table('mass_leaves')->where('id', $row->id)->first());
        }));
    }

    private function valid(Request $request): array
    {
        $v = $request->validate(['leave_date' => ['required', 'date_format:Y-m-d'], 'description' => ['required', 'string', 'max:500'], 'company_code' => ['nullable', 'string', 'max:50']]);
        if ($this->leave->workDays($v['leave_date'], $v['leave_date']) !== 1) {
            throw ValidationException::withMessages(['leave_date' => ['This date is not a work day (weekend or holiday).']]);
        }
        if ($this->db()->table('mass_leaves')->where('leave_date', $v['leave_date'])->where('status', 'Posted')
            ->when($v['company_code'] ?? null, fn ($q, $c) => $q->where(fn ($w) => $w->whereNull('company_code')->orWhere('company_code', $c)))->exists()) {
            throw ValidationException::withMessages(['leave_date' => ['A mass leave is already posted on this date.']]);
        }

        return $v;
    }

    /** @return list<array{id:int, employee_no:string, full_name:string, company_code:?string, balance:string, after:?string, take:bool, short:bool, note:string}> */
    private function rows(object $me, array $v, bool $lock): array
    {
        $date = $v['leave_date'];
        $year = (int) substr($date, 0, 4);
        $people = $this->scope->employees($me)->where('employees.employment_status', 'Active')->where(fn ($q) => $q->whereNull('employees.join_date')->orWhere('employees.join_date', '<=', $date))
            ->when($v['company_code'] ?? null, fn ($q, $c) => $q->where('employees.company_code', $c))->when($lock, fn ($q) => $q->lockForUpdate())
            ->orderBy('employees.employee_no')->get(['employees.id', 'employees.employee_no', 'employees.full_name', 'employees.company_code']);
        $away = $this->db()->table('leave_entries as l')->whereIn('l.employee_id', $people->pluck('id'))->where('l.leave_type_code', LeaveService::ANNUAL)->where('l.kind', 'Taken')
            ->where('l.date_from', '<=', $date)->where('l.date_to', '>=', $date)->whereNotExists(fn ($q) => $q->from('leave_entries as r')->whereColumn('r.reversal_of_id', 'l.id'))
            ->pluck('l.employee_id')->flip();
        $out = [];
        foreach ($people as $e) {
            $b = $this->leave->balance($e->id, $year);
            $on = isset($away[$e->id]);
            $short = ! $on && bccomp($b['balance'], '1', 2) < 0;
            $out[] = ['id' => $e->id, 'employee_no' => $e->employee_no, 'full_name' => $e->full_name, 'company_code' => $e->company_code, 'balance' => $b['balance'],
                'after' => $on ? null : bcsub($b['balance'], '1', 2), 'take' => ! $on, 'short' => $short,
                'note' => $on ? 'Already on annual leave that day' : ($short ? (bccomp($b['entitled'], '0', 2) <= 0 ? "No annual leave posted for $year" : 'Not enough balance') : '')];
        }

        return $out;
    }

    private function view(object $r): array
    {
        return ['id' => $r->id, 'number' => $r->number, 'leave_date' => $r->leave_date, 'entitlement_year' => $r->entitlement_year, 'description' => $r->description,
            'company_code' => $r->company_code, 'status' => $r->status, 'employees' => $r->employees, 'skipped' => $r->skipped, 'cancel_reason' => $r->cancel_reason,
            'created_at' => $r->created_at, 'version' => $r->version];
    }

    private function may(Request $request, ?string $button = null): void
    {
        $m = $this->schema->menus(self::MENU);
        $this->allow($request, self::MENU, $m[$button === null ? 'open' : 'edit'], $button);
    }
}
