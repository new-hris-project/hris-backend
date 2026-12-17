<?php

namespace App\Http\Controllers\Hris;

use App\Services\Hris\AccessService;
use App\Services\Hris\AuditService;
use App\Services\Hris\EmployeeScope;
use App\Services\Hris\HrisTime;
use App\Services\Hris\Payroll\PayrollData;
use App\Services\Hris\SchemaService;
use App\Services\Hris\SessionService;
use App\Services\Hris\TimeManagement\AttendanceStatus;
use App\Services\Hris\TimeManagement\DailyWages;
use App\Services\Hris\TimeManagement\EssTimeData;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Time Management (the user, 11-12-2026; findings image37-44). Shifts stay in ESS (Shift Setting), see AttendanceStatus.
 * - Attendance Report: the status of every employee per day of a period.
 * - Attendance Payment: the salary items paid per day, the statuses they pay and the cut-off day of each company.
 * - Daily Wages Calculation and the Daily Wages Report (DailyWages): the payroll pays the results.
 * - Work Schedule: the shift of an employee per day; Change Shift adds an ESS shift row for a date range (trn_shift), which the
 *   ESS app uses too.
 * Lists are paged on the server; only the employees of the data scope of the user.
 */
class TimeManagementController extends HrisController
{
    public const REPORT = '/attendance_report';

    public const PAYMENT = '/attendance_payment';

    public const CALC = '/daily_wages_calc';

    public const WAGES = '/daily_wages_report';

    public const SCHEDULE = '/work_schedule';

    private const PERIOD = ['required', 'regex:/^(19|20)\d{2}-(0[1-9]|1[0-2])$/'];

    private const PER = 100;

    /** the basic salary is not an item of the payroll lines: it cannot be paid per day here */
    private const BASIC = 'I01';

    private const BATCH = 150;

    private const COLS = ['employees.id', 'employees.employee_no', 'employees.full_name', 'employees.company_code', 'employees.physical_location_code',
        'employees.department_code', 'employees.job_title_code', 'employees.job_level_code', 'employees.join_date', 'employees.resign_date', 'employees.employment_status'];

    public function __construct(SessionService $sessions, AuditService $audit, AccessService $access, private EmployeeScope $scope, private SchemaService $schema,
        private AttendanceStatus $status, private DailyWages $wages, private EssTimeData $ess)
    {
        parent::__construct($sessions, $audit, $access);
    }

    /* ---------- Attendance Report ---------- */

    public function attendance(Request $request)
    {
        $v = $request->validate(['from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'search' => ['nullable', 'string', 'max:100'], 'status' => ['nullable', 'string', 'max:50'], 'page' => ['nullable', 'integer', 'between:1,100000'],
            // Save to Excel (UAT B6, 14-12-2026) reads every page in larger pages; the screen keeps 100 rows a page
            'limit' => ['nullable', 'integer', 'between:1,1000']]);
        $this->may($request, self::REPORT);
        $size = (int) ($v['limit'] ?? self::PER);
        if ((strtotime($v['to']) - strtotime($v['from'])) / 86400 > 61) {
            throw ValidationException::withMessages(['to' => ['Use a period of at most 62 days.']]);
        }
        $q = $this->employeesIn($request, $v['from'], $v['to'], $v['search'] ?? '');
        $page = (int) ($v['page'] ?? 1);
        $codes = $this->status->codes();
        // one status: the days of that status only (all employees are read, a few hundred at a time)
        if (($v['status'] ?? '') !== '') {
            $rows = [];
            $total = 0;
            $skip = ($page - 1) * $size;
            foreach ($q->orderBy('employees.employee_no')->get(self::COLS)->chunk(300) as $part) {
                $days = $this->status->days($part->all(), $v['from'], $v['to']);
                foreach ($part as $e) {
                    foreach ($days[(int) $e->id] ?? [] as $d) {
                        if ($d['status'] === $v['status']) {
                            if ($total >= $skip && count($rows) < $size) {
                                $rows[] = $this->dayRow($e, $d);
                            }
                            $total++;
                        }
                    }
                }
            }

            return $this->ok(['total' => $total, 'pages' => max(1, (int) ceil($total / $size)), 'rows' => $rows, 'codes' => array_values($codes), 'ess_error' => $this->status->essError]);
        }
        $n = (int) ((strtotime($v['to']) - strtotime($v['from'])) / 86400) + 1;
        $per = max(1, intdiv($size, $n));
        $count = (clone $q)->count();
        $list = $q->orderBy('employees.employee_no')->offset(($page - 1) * $per)->limit($per)->get(self::COLS)->all();
        $days = $this->status->days($list, $v['from'], $v['to']);
        $rows = [];
        foreach ($list as $e) {
            foreach ($days[(int) $e->id] ?? [] as $d) {
                $rows[] = $this->dayRow($e, $d);
            }
        }

        return $this->ok(['total' => $count * $n, 'employees' => $count, 'pages' => max(1, (int) ceil($count / $per)), 'rows' => $rows, 'codes' => array_values($codes), 'ess_error' => $this->status->essError]);
    }

    private function dayRow(object $e, array $d): array
    {
        return ['employee_no' => $e->employee_no, 'name' => $e->full_name] + $d;
    }

    /* ---------- Attendance Payment ---------- */

    public function setup(Request $request)
    {
        $this->may($request, self::PAYMENT);
        $items = $base = [];
        foreach ($this->db()->table('master_records')->where('collection', '/komponen_gaji')->where('status', 'Active')->orderBy('record_key')->get(['record_key', 'name', 'data']) as $m) {
            $d = json_decode((string) $m->data, true) ?: [];
            // only an item calculated by Attendance Payment (findings A2-24, 16-12-2026); never one set to Monthly (the user, 14-12-2026)
            if (($d['sistem'] ?? '') === PayrollData::ATTENDANCE_PAYMENT && ($d['value_type'] ?? '') !== 'Monthly' && (string) $m->record_key !== self::BASIC) {
                $items[] = ['code' => (string) $m->record_key, 'name' => (string) ($m->name ?: ($d['nama'] ?? '')), 'iod' => (string) ($d['iod'] ?? ''), 'method' => (string) ($d['metode'] ?? '')];
            } elseif (($d['iod'] ?? '') === 'Income' && (($d['sistem'] ?? '') === '' || in_array((string) $m->record_key, config('hris.basic_items'), true))) {
                $base[] = ['code' => (string) $m->record_key, 'name' => (string) ($m->name ?: ($d['nama'] ?? ''))];
            }
        }
        $daily = [];
        $forms = $this->wages->formulas();
        foreach ($this->db()->table('daily_items')->orderBy('item_code')->get(['item_code', 'is_active', 'updated_at', 'updated_by', 'version']) as $r) {
            $daily[(string) $r->item_code] = ['code' => (string) $r->item_code, 'active' => (bool) $r->is_active, 'statuses' => [], 'updated_at' => $r->updated_at, 'version' => (int) $r->version]
                + ($forms[(string) $r->item_code] ?? []);
        }
        foreach ($this->db()->table('daily_item_statuses')->where('is_active', true)->orderBy('status_code')->get(['item_code', 'status_code']) as $s) {
            if (isset($daily[(string) $s->item_code])) {
                $daily[(string) $s->item_code]['statuses'][] = (string) $s->status_code;
            }
        }
        $cut = $this->wages->cutoffs();
        $companies = $this->db()->table('master_records')->where('collection', '/perusahaan')->where('status', 'Active')->orderBy('record_key')->get(['record_key', 'name'])
            ->map(fn ($c) => ['code' => (string) $c->record_key, 'name' => (string) $c->name, 'cutoff' => $cut[(string) $c->record_key] ?? null])->all();

        return $this->ok(['items' => $items, 'base_items' => $base, 'bases' => DailyWages::PAY_BASES, 'daily' => array_values($daily), 'codes' => array_values($this->status->codes()), 'companies' => $companies,
            'default_cutoff' => $this->wages->defaultCutoff(), 'ess_error' => $this->status->essError]);
    }

    /**
     * A daily item of Attendance Payment: only an item calculated by Attendance Payment (findings A2-24, 16-12-2026), its paid
     * attendance codes (many at once) and the formula of the rate per day: the amount of the item, a base item / a divisor the
     * user gives, or a fixed amount per day (DailyWages).
     */
    public function saveItem(Request $request)
    {
        $v = $request->validate(['item_code' => ['required', 'string', 'max:50'], 'active' => ['required', 'boolean'], 'statuses' => ['present', 'array', 'max:200'],
            'statuses.*' => ['string', 'max:50', 'distinct'], 'basis' => ['nullable', 'in:'.implode(',', DailyWages::PAY_BASES)], 'base_item_code' => ['nullable', 'string', 'max:50'],
            'divisor' => ['nullable', 'numeric', 'gt:0', 'max:999.99', 'regex:/^\d{1,3}(\.\d{1,2})?$/'], 'amount' => ['nullable', 'numeric', 'gt:0', 'max:999999999999']]);
        $this->may($request, self::PAYMENT, 'Edit');
        $me = $this->user($request);
        $item = $this->db()->table('master_records')->where('collection', '/komponen_gaji')->where('status', 'Active')->where('record_key', $v['item_code'])->first(['data']);
        if (! $item) {
            throw ValidationException::withMessages(['item_code' => ['This salary item is not found or not active.']]);
        }
        $data = json_decode((string) $item->data, true) ?: [];
        if (($data['sistem'] ?? '') !== PayrollData::ATTENDANCE_PAYMENT || $v['item_code'] === self::BASIC) {
            throw ValidationException::withMessages(['item_code' => ['Choose a salary item with Calculated by another module = Attendance Payment.']]);
        }
        if (($data['value_type'] ?? '') === 'Monthly') {
            throw ValidationException::withMessages(['item_code' => ['This salary item is Monthly: it does not read the attendance. Set it to Daily in Salary Items first.']]);
        }
        $codes = $this->status->codes();
        $bad = array_values(array_diff($v['statuses'], array_keys($codes)));
        if ($bad) {
            throw ValidationException::withMessages(['statuses' => ['Unknown attendance status: '.implode(', ', $bad)]]);
        }
        if ($v['active'] && ! $v['statuses']) {
            throw ValidationException::withMessages(['statuses' => ['Choose at least one attendance status that is paid.']]);
        }
        $basis = $v['basis'] ?? DailyWages::PAY_ITEM;
        if ($basis === DailyWages::PAY_BASE) {
            $b = $this->db()->table('master_records')->where('collection', '/komponen_gaji')->where('status', 'Active')->where('record_key', (string) ($v['base_item_code'] ?? ''))->first(['record_key', 'data']);
            $bd = $b ? json_decode((string) $b->data, true) ?: [] : [];
            if (! $b || ($bd['iod'] ?? '') !== 'Income' || (($bd['sistem'] ?? '') !== '' && ! in_array((string) $b->record_key, config('hris.basic_items'), true))) {
                throw ValidationException::withMessages(['base_item_code' => ['Choose the base item (an active Income item).']]);
            }
            if (($v['divisor'] ?? null) === null) {
                throw ValidationException::withMessages(['divisor' => ['Give the number the base item is divided by (e.g. 25 days).']]);
            }
        }
        if ($basis === DailyWages::PAY_FIXED && ($v['amount'] ?? null) === null) {
            throw ValidationException::withMessages(['amount' => ['Give the amount per day.']]);
        }
        $form = ['basis' => $basis, 'base_item_code' => $basis === DailyWages::PAY_BASE ? $v['base_item_code'] : null, 'divisor' => $basis === DailyWages::PAY_BASE ? (string) $v['divisor'] : null,
            'amount' => $basis === DailyWages::PAY_FIXED ? (string) $v['amount'] : null];

        return $this->ok($this->atomic(function () use ($v, $me, $form) {
            $db = $this->db();
            $now = HrisTime::now();
            $old = $db->table('daily_items')->where('item_code', $v['item_code'])->lockForUpdate()->first(['id', 'version', 'is_active', 'basis', 'base_item_code', 'divisor', 'amount']);
            if ($old) {
                $db->table('daily_items')->where('id', $old->id)->update($form + ['is_active' => $v['active'], 'version' => $old->version + 1, 'updated_at' => $now, 'updated_by' => $me->id]);
            } else {
                $db->table('daily_items')->insert($form + ['item_code' => $v['item_code'], 'is_active' => $v['active'], 'created_at' => $now, 'created_by' => $me->id, 'updated_at' => $now, 'updated_by' => $me->id]);
            }
            $before = $db->table('daily_item_statuses')->where('item_code', $v['item_code'])->where('is_active', true)->pluck('status_code')->all();
            $db->table('daily_item_statuses')->where('item_code', $v['item_code'])->whereNotIn('status_code', $v['statuses'] ?: ['~'])
                ->update(['is_active' => false, 'updated_at' => $now, 'updated_by' => $me->id]);
            foreach ($v['statuses'] as $s) {
                $db->table('daily_item_statuses')->upsert([['item_code' => $v['item_code'], 'status_code' => $s, 'is_active' => true, 'created_at' => $now, 'created_by' => $me->id, 'updated_at' => $now, 'updated_by' => $me->id]],
                    ['item_code', 'status_code'], ['is_active', 'updated_at', 'updated_by']);
            }
            $this->audit->add(['action' => 'Edit', 'route' => self::PAYMENT, 'record' => 'Daily item '.$v['item_code'],
                'before' => ['active' => $old ? (bool) $old->is_active : null, 'statuses' => $before] + ($old ? array_intersect_key((array) $old, $form) : []),
                'after' => ['active' => $v['active'], 'statuses' => $v['statuses']] + $form], $me);

            return ['saved' => true];
        }));
    }

    public function saveCutoff(Request $request)
    {
        $v = $request->validate(['company_code' => ['required', 'string', 'max:30'], 'cutoff_day' => ['required', 'integer', 'between:1,28']]);
        $this->may($request, self::PAYMENT, 'Edit');
        $me = $this->user($request);
        if (! $this->db()->table('master_records')->where('collection', '/perusahaan')->where('record_key', $v['company_code'])->exists()) {
            throw ValidationException::withMessages(['company_code' => ['This company is not found.']]);
        }

        return $this->ok($this->atomic(function () use ($v, $me) {
            $db = $this->db();
            $now = HrisTime::now();
            $old = $db->table('daily_cutoffs')->where('company_code', $v['company_code'])->lockForUpdate()->first(['id', 'version', 'cutoff_day']);
            if ($old) {
                $db->table('daily_cutoffs')->where('id', $old->id)->update(['cutoff_day' => $v['cutoff_day'], 'version' => $old->version + 1, 'updated_at' => $now, 'updated_by' => $me->id]);
            } else {
                $db->table('daily_cutoffs')->insert(['company_code' => $v['company_code'], 'cutoff_day' => $v['cutoff_day'], 'created_at' => $now, 'created_by' => $me->id, 'updated_at' => $now, 'updated_by' => $me->id]);
            }
            $this->audit->add(['action' => 'Edit', 'route' => self::PAYMENT, 'record' => 'Cut-off '.$v['company_code'], 'before' => ['cutoff_day' => $old?->cutoff_day], 'after' => ['cutoff_day' => $v['cutoff_day']]], $me);

            return ['saved' => true];
        }));
    }

    /* ---------- Daily Wages Calculation ---------- */

    /** the employees of the period (those in a daily item are calculated), with the cut-off range of their company */
    public function calcEmployees(Request $request)
    {
        $v = $request->validate(['period' => self::PERIOD, 'search' => ['nullable', 'string', 'max:100'], 'page' => ['nullable', 'integer', 'between:1,100000']]);
        $this->may($request, self::CALC);
        [$a, $z] = $this->periodRange($v['period']);
        $q = $this->employeesIn($request, $a, $z, $v['search'] ?? '');
        $total = (clone $q)->count();
        $cut = $this->wages->cutoffs();
        $def = $this->wages->defaultCutoff();
        $list = $q->orderBy('employees.employee_no')->offset(((int) ($v['page'] ?? 1) - 1) * self::PER)->limit(self::PER)->get(self::COLS);
        $done = $this->db()->table('daily_wage_results')->where('period', $v['period'])->where('is_active', true)->whereIn('employee_id', $list->pluck('id'))
            ->selectRaw('employee_id, MAX(updated_at) at')->groupBy('employee_id')->pluck('at', 'employee_id');
        $names = $this->names(['/perusahaan' => $list->pluck('company_code'), '/posisi' => $list->pluck('job_title_code'), '/department' => $list->pluck('department_code'), '/tingkat_jabatan' => $list->pluck('job_level_code')]);
        $rows = $list->map(function ($e) use ($v, $cut, $def, $done, $names) {
            [$f, $t] = DailyWages::range($v['period'], $cut[(string) $e->company_code] ?? $def);

            return ['employee_no' => $e->employee_no, 'name' => $e->full_name, 'company' => $e->company_code, 'company_name' => $names['/perusahaan'][$e->company_code] ?? '',
                'job_title' => $e->job_title_code, 'job_title_name' => $names['/posisi'][$e->job_title_code] ?? '', 'organization' => $e->department_code,
                'organization_name' => $names['/department'][$e->department_code] ?? '', 'job_level' => $e->job_level_code, 'job_level_name' => $names['/tingkat_jabatan'][$e->job_level_code] ?? '',
                'from' => $f, 'to' => $t, 'calculated_at' => $done[$e->id] ?? null];
        })->all();

        return $this->ok(['total' => $total, 'pages' => max(1, (int) ceil($total / self::PER)), 'rows' => $rows, 'items' => array_values(array_unique(array_merge(array_keys($this->wages->items()), array_column($this->wages->penaltyRows($z), 'item_code'))))]);
    }

    /** one batch: all employees of the scope (offset) or the chosen ones; the screen calls it again with next until done */
    public function calculate(Request $request)
    {
        $v = $request->validate(['period' => self::PERIOD, 'employee_nos' => ['nullable', 'array', 'max:5000'], 'employee_nos.*' => ['string', 'max:30'],
            'offset' => ['nullable', 'integer', 'min:0']]);
        $this->may($request, self::CALC, 'Edit');
        $me = $this->user($request);
        [$a0, $z0] = $this->periodRange($v['period']);
        if (! $this->wages->items() && ! $this->wages->penaltyRows($z0)) {
            throw new HrisStop(422, 'NO_DAILY_ITEM', 'No salary item is paid or deducted per day yet. Set one in Attendance Payment or Attendance Penalty first.');
        }
        // the user, 11-12-2026: no change that makes a processed or posted payroll inconsistent - the daily wages of its month stay
        $lock = app(\App\Services\Hris\PayrollMonthLock::class);
        $done = array_intersect_key($lock->everyone($v['period']), [$v['period'] => true]);
        if ($done) {
            throw new HrisStop(409, 'PAYROLL_PROCESSED', 'The payroll of '.$v['period'].' is already '.($done[$v['period']] === 'Posted' ? 'posted' : 'processed')
                .' and uses these daily wages. '.($done[$v['period']] === 'Posted' ? 'Unpost and ungenerate' : 'Ungenerate').' the payroll of '.$v['period'].' in Payroll Process first, then calculate again. Nothing was changed.');
        }
        [$a, $z] = $this->periodRange($v['period']);
        $q = $this->employeesIn($request, $a, $z, '');
        if (! empty($v['employee_nos'])) {
            $q->whereIn('employees.employee_no', $v['employee_nos']);
        }
        $total = (clone $q)->count();
        $offset = (int) ($v['offset'] ?? 0);
        $list = $q->orderBy('employees.id')->offset($offset)->limit(self::BATCH)->get(self::COLS)->all();
        $out = $this->wages->calculate($list, $v['period'], (int) $me->id);
        $next = $offset + count($list);
        if ($offset === 0 || $next >= $total) {
            $this->atomic(fn () => $this->audit->add(['action' => 'Process', 'route' => self::CALC, 'record' => 'Daily Wages '.$v['period'],
                'detail' => ($offset === 0 ? 'Started' : 'Finished').": $total employee(s)".(! empty($v['employee_nos']) ? ' chosen' : '')], $me));
        }

        return $this->ok($out + ['total' => $total, 'next' => $next >= $total ? null : $next]);
    }

    /* ---------- Daily Wages Report ---------- */

    public function wagesReport(Request $request)
    {
        $v = $request->validate(['period' => self::PERIOD, 'search' => ['nullable', 'string', 'max:100'], 'page' => ['nullable', 'integer', 'between:1,100000']]);
        $this->may($request, self::WAGES);
        $q = $this->scope->employees($this->user($request))->whereIn('employees.id', $this->db()->table('daily_wage_results')->where('period', $v['period'])->where('is_active', true)->select('employee_id'));
        $this->search($q, $v['search'] ?? '');
        $total = (clone $q)->count();
        $list = $q->orderBy('employees.employee_no')->offset(((int) ($v['page'] ?? 1) - 1) * self::PER)->limit(self::PER)->get(['employees.id', 'employees.employee_no', 'employees.full_name']);
        $res = $this->db()->table('daily_wage_results')->where('period', $v['period'])->where('is_active', true)->whereIn('employee_id', $list->pluck('id'))->get();
        $by = [];
        $codes = [];
        foreach ($res as $r) {
            $x = $this->wages->open($r);
            $by[(int) $r->employee_id][(string) $r->item_code] = ['days' => (int) $r->days, 'rate' => $x['rate'], 'amount' => $x['amount']];
            $by[(int) $r->employee_id]['~'] = [substr((string) $r->date_from, 0, 10), substr((string) $r->date_to, 0, 10), (string) $r->updated_at];
            $codes[(string) $r->item_code] = true;
        }
        ksort($codes);
        $names = $this->names(['/komponen_gaji' => array_keys($codes)])['/komponen_gaji'];
        $rows = $list->map(function ($e) use ($by) {
            $x = $by[(int) $e->id] ?? [];
            $range = $x['~'] ?? ['', '', ''];
            unset($x['~']);
            $sum = '0';
            foreach ($x as $i) {
                $sum = bcadd($sum, $i['amount'] ?: '0', 2);
            }

            return ['employee_no' => $e->employee_no, 'name' => $e->full_name, 'from' => $range[0], 'to' => $range[1], 'calculated_at' => $range[2], 'items' => $x, 'total' => rtrim(rtrim($sum, '0'), '.')];
        })->all();

        return $this->ok(['total' => $total, 'pages' => max(1, (int) ceil($total / self::PER)), 'rows' => $rows,
            'items' => array_map(fn ($c) => ['code' => $c, 'name' => $names[$c] ?? ''], array_keys($codes))]);
    }

    /** the days of one employee: each date, its status and the items it paid */
    public function wagesDetail(Request $request, string $no)
    {
        $v = $request->validate(['period' => self::PERIOD]);
        $this->may($request, self::WAGES);
        $e = $this->scope->employees($this->user($request))->where('employees.employee_no', $no)->first(self::COLS) ?? throw new HrisStop(404, 'NOT_FOUND', 'This employee is not found.');
        $res = $this->db()->table('daily_wage_results')->where('period', $v['period'])->where('is_active', true)->where('employee_id', $e->id)->orderBy('item_code')->get();
        if ($res->isEmpty()) {
            return $this->ok(['days' => [], 'items' => []]);
        }
        $from = substr((string) $res->min('date_from'), 0, 10);
        $to = substr((string) $res->max('date_to'), 0, 10);
        $days = $this->status->days([$e], $from, $to)[(int) $e->id] ?? [];
        $items = [];
        foreach ($res as $r) {
            $items[] = ['code' => (string) $r->item_code, 'days' => (int) $r->days, 'dates' => array_keys(json_decode((string) $r->data, true) ?: [])] + $this->wages->open($r);
        }

        return $this->ok(['employee_no' => $e->employee_no, 'name' => $e->full_name, 'from' => $from, 'to' => $to, 'days' => array_values($days), 'items' => $items]);
    }

    /* ---------- Work Schedule ---------- */

    public function schedule(Request $request)
    {
        $v = $request->validate(['employee_no' => ['required', 'string', 'max:30'], 'month' => self::PERIOD]);
        $this->may($request, self::SCHEDULE);
        $e = $this->scope->employees($this->user($request))->where('employees.employee_no', $v['employee_no'])->first(self::COLS) ?? throw new HrisStop(404, 'NOT_FOUND', 'This employee is not found.');
        $from = $v['month'].'-01';
        $to = date('Y-m-t', strtotime($from));
        $days = $this->status->days([$e], $from, $to)[(int) $e->id] ?? [];
        $names = $this->names(['/perusahaan' => [$e->company_code], '/posisi' => [$e->job_title_code], '/department' => [$e->department_code], '/tingkat_jabatan' => [$e->job_level_code], '/lokasi' => [$e->physical_location_code]]);
        $own = [];
        try {
            // full-api (Evan team, 12-12-2026): from the ESS API, not the ESS database
            $own = array_map(fn (array $r) => (object) array_diff_key($r, ['nik' => 0]),
                array_slice($this->ess->rows([$e->employee_no], $from, $to, true)['shifts'] ?? [], 0, 50));
        } catch (\Throwable) {
            $this->status->essError ??= 'The ESS shifts could not be read.';
        }

        return $this->ok([
            'employee' => ['employee_no' => $e->employee_no, 'name' => $e->full_name, 'status' => $e->employment_status,
                'company' => [$e->company_code, $names['/perusahaan'][$e->company_code] ?? ''], 'location' => [$e->physical_location_code, $names['/lokasi'][$e->physical_location_code] ?? ''],
                'organization' => [$e->department_code, $names['/department'][$e->department_code] ?? ''], 'job_title' => [$e->job_title_code, $names['/posisi'][$e->job_title_code] ?? ''],
                'job_level' => [$e->job_level_code, $names['/tingkat_jabatan'][$e->job_level_code] ?? '']],
            'days' => array_values($days), 'shifts' => array_values($this->status->shifts()), 'history' => $own,
            'can_change' => $this->access->canUse($this->user($request), $this->schema->menus(self::SCHEDULE)['edit'], 'Edit'), 'ess_error' => $this->status->essError,
        ]);
    }

    /** Change Shift: a shift for a date range (no end = from then on) in ESS trn_shift; the latest start that covers a day wins */
    public function changeShift(Request $request)
    {
        $v = $request->validate(['employee_no' => ['required', 'string', 'max:30'], 'shift_code' => ['required', 'string', 'max:3'],
            'from' => ['required', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from']]);
        $this->may($request, self::SCHEDULE, 'Edit');
        $me = $this->user($request);
        $e = $this->scope->employees($me)->where('employees.employee_no', $v['employee_no'])->first(self::COLS) ?? throw new HrisStop(404, 'NOT_FOUND', 'This employee is not found.');
        try {
            $known = in_array($v['shift_code'], array_map(fn (array $s) => (string) $s['kode'], $this->ess->masters()['shifts'] ?? []), true);
        } catch (\Throwable) {
            throw new HrisStop(503, 'ESS_UNAVAILABLE', 'The ESS shifts cannot be reached from this server. Nothing was saved.');
        }
        if (! $known) {
            throw ValidationException::withMessages(['shift_code' => ['This shift is not found in Shift Setting.']]);
        }
        if ($e->resign_date && $v['from'] > substr((string) $e->resign_date, 0, 10) && substr((string) $e->resign_date, 0, 10) >= substr((string) $e->join_date, 0, 10)) {
            throw ValidationException::withMessages(['from' => ['The employee has left on '.substr((string) $e->resign_date, 0, 10).'.']]);
        }
        $locked = $this->db()->table('attendance_days')->where('employee_id', $e->id)->where('is_locked', true)->where('work_date', '>=', $v['from'])
            ->when($v['to'] ?? null, fn ($q, $to) => $q->where('work_date', '<=', $to))->min('work_date');
        if ($locked) {
            throw ValidationException::withMessages(['from' => ["The attendance of $locked is locked by a posted payroll. Start after it."]]);
        }
        try {
            $this->ess->changeShift($e->employee_no, $v['shift_code'], $v['from'], $v['to'] ?? null, mb_substr((string) $me->user_id, 0, 10));
        } catch (HrisStop $x) {
            if ($x->errorCode === 'SHIFT_NOT_FOUND') {
                throw ValidationException::withMessages(['shift_code' => ['This shift is not found in Shift Setting.']]);
            }
            throw new HrisStop(503, 'ESS_UNAVAILABLE', 'The ESS shifts cannot be reached from this server. Nothing was saved.');
        }
        $this->atomic(fn () => $this->audit->add(['action' => 'Edit', 'route' => self::SCHEDULE, 'record' => 'Shift '.$e->employee_no,
            'after' => ['shift' => $v['shift_code'], 'from' => $v['from'], 'to' => $v['to'] ?? null]], $me));

        return $this->ok(['saved' => true]);
    }

    /* ---------- helpers ---------- */

    /** the employees of the scope who work in part of the period */
    private function employeesIn(Request $request, string $from, string $to, string $search)
    {
        $q = $this->scope->employees($this->user($request))->where('employees.employee_no', 'not like', '~%')
            ->where(fn ($w) => $w->whereNull('employees.join_date')->orWhere('employees.join_date', '<=', $to))
            ->where(fn ($w) => $w->whereNull('employees.resign_date')->orWhere('employees.resign_date', '>=', $from)->orWhereColumn('employees.resign_date', '<', 'employees.join_date'));
        $this->search($q, $search);

        return $q;
    }

    private function search($q, string $search): void
    {
        if (trim($search) !== '') {
            $like = '%'.addcslashes(trim($search), '%_\\').'%';
            $q->where(fn ($w) => $w->where('employees.employee_no', 'like', $like)->orWhere('employees.full_name', 'like', $like));
        }
    }

    /** @return array{0:string, 1:string} the widest range of the period over the cut-off days in use */
    private function periodRange(string $period): array
    {
        $days = array_merge([$this->wages->defaultCutoff()], array_values($this->wages->cutoffs()));
        $a = $z = null;
        foreach (array_unique($days) as $d) {
            [$f, $t] = DailyWages::range($period, $d);
            $a = $a === null || $f < $a ? $f : $a;
            $z = $z === null || $t > $z ? $t : $z;
        }

        return [$a, $z];
    }

    /** @param array<string, iterable> $keys collection => codes @return array<string, array<string, string>> */
    private function names(array $keys): array
    {
        $out = [];
        foreach ($keys as $c => $codes) {
            $codes = array_values(array_unique(array_filter(array_map('strval', is_array($codes) ? $codes : collect($codes)->all()))));
            $out[$c] = $codes ? $this->db()->table('master_records')->where('collection', $c)->whereIn('record_key', $codes)->pluck('name', 'record_key')->map(fn ($n) => (string) $n)->all() : [];
        }

        return $out;
    }

    private function may(Request $request, string $menu, ?string $button = null): void
    {
        $m = $this->schema->menus($menu);
        $this->allow($request, $menu, $m[$button === null ? 'open' : 'edit'], $button);
    }
}
