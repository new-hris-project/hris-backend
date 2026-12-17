<?php

namespace App\Http\Controllers\Hris;

use App\Services\Hris\AccessService;
use App\Services\Hris\AuditService;
use App\Services\Hris\EmployeeScope;
use App\Services\Hris\ModuleStore;
use App\Services\Hris\Payroll\Engine;
use App\Services\Hris\Payroll\IncomeMaster;
use App\Services\Hris\Payroll\PayrollData;
use App\Services\Hris\Payroll\Q;
use App\Services\Hris\Payroll\Rules;
use App\Services\Hris\SchemaService;
use App\Services\Hris\SessionService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * PPh-21 Income Master (UAT 11-12-2026, as Pro-Int): per employee and year, the income of each month by PPh item of the
 * 1721-A1 and by method (Netto, Gross Up), for months that are not paid by the payroll of HRIS (before go-live, outside
 * payroll). One record per employee and year that is not canceled: Open (can be changed) -> Approved. The amounts are only
 * kept in the sealed part; the audit says which record was changed. Item 02 (Tunjangan PPh) is calculated, never entered.
 */
class PphIncomeController extends HrisController
{
    private const COLLECTION = IncomeMaster::COLLECTION;

    private const MENU = '/pph_income_master';

    /** the PPh items that are entered; their names come from the PPh Item master */
    private const INPUT = IncomeMaster::INPUT;

    private const CALCULATED = IncomeMaster::CALCULATED;

    private const METHODS = ['netto' => 'Netto', 'gross' => 'Gross Up'];

    private const MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];

    public function __construct(SessionService $sessions, AuditService $audit, AccessService $access, private EmployeeScope $scope,
        private SchemaService $schema, private ModuleStore $store)
    {
        parent::__construct($sessions, $audit, $access);
    }

    /** The records of a year (or every year) of the employees in the data scope, without amounts. */
    public function index(Request $request)
    {
        $v = $request->validate(['year' => ['nullable', 'regex:/^(19|20)\d{2}$/']]);
        $this->allow($request, self::MENU, $this->menus());
        $rows = $this->store->query(self::COLLECTION)->join('employees as e', 'e.id', '=', 'module_records.employee_id')
            ->whereIn('module_records.employee_id', $this->scope->employees($this->user($request))->select('employees.id'))
            ->when($v['year'] ?? null, fn ($q, $y) => $q->where('module_records.record_date', $y.'-01-01'))
            ->orderByDesc('module_records.record_date')->orderBy('e.employee_no')
            ->get(['module_records.id', 'module_records.status', 'module_records.version', 'module_records.data', 'module_records.updated_at', 'e.employee_no', 'e.full_name']);

        return $this->ok($rows->map(function ($r) {
            $d = json_decode((string) $r->data, true) ?: [];

            return ['id' => (int) $r->id, 'employee_no' => $r->employee_no, 'full_name' => $r->full_name, 'year' => (string) ($d['year'] ?? ''), 'months' => $d['months'] ?? [], 'kpp' => (string) ($d['kpp'] ?? ''),
                'reason' => (string) ($d['reason'] ?? ''), 'status' => $r->status, 'version' => (int) $r->version, 'updated_at' => $r->updated_at];
        })->values()->all());
    }

    /**
     * The Approved months of a year of the employees in the data scope, per PPh item with the calculated Tunjangan PPh (02)
     * and the PPh 21: the 1721-A1 counts them like payroll months. Months paid by the payroll are left out.
     */
    public function approved(Request $request)
    {
        $v = $request->validate(['year' => ['required', 'regex:/^(19|20)\d{2}$/']]);
        $this->allow($request, '/bupot_a1', array_values(array_unique(array_merge($this->menus(), $this->schema->menus('/bupot_a1')['open']))));
        $recs = $this->store->query(self::COLLECTION)->where('status', 'Approved')->where('record_date', $v['year'].'-01-01')
            ->whereIn('employee_id', $this->scope->employees($this->user($request))->select('employees.id'))->get();
        if ($recs->isEmpty()) {
            return $this->ok([]);
        }
        $ids = $recs->pluck('employee_id')->map(fn ($x) => (int) $x)->all();
        $no = $this->db()->table('employees')->whereIn('id', $ids)->pluck('employee_no', 'id');
        $engine = new Engine($data = app(PayrollData::class)->load($ids, $v['year']));
        $out = [];
        foreach ($recs as $r) {
            $by = IncomeMaster::byMonth($this->store->fields($r), $v['year']);
            foreach ($engine->incomeTax((int) $r->employee_id, $v['year']) as $p => $t) {
                $items = [];
                foreach ($by[$p] ?? ['netto' => [], 'gross' => []] as $part) {
                    foreach ($part as $code => $amount) {
                        $items[$code] = ($items[$code] ?? 0) + $amount;
                    }
                }
                $items['02'] = (int) Q::text($t['allow']);
                // A4-10 (the user, 17-12-2026): the bruto, PTKP and TER rate of the month for e-Bupot 21 Monthly (BPMP)
                $out[] = ['no' => $no[$r->employee_id] ?? null, 'period' => $p, 'items' => $items, 'pph' => Q::text(Q::round($t['pph'])), 'final' => $t['final'],
                    'bruto' => Q::text(Q::round($t['bruto'])), 'rate' => $t['final'] ? '0' : Q::text($t['rate']), 'ptkp' => $data->taxStatus((int) $r->employee_id, $p)];
            }
        }

        return $this->ok($out);
    }

    /** One employee and year: the employee, the PPh items, the months paid by payroll and the record that is not canceled. */
    public function show(Request $request)
    {
        $v = $request->validate(['employee' => ['required', 'string', 'max:30'], 'year' => ['required', 'regex:/^(19|20)\d{2}$/']]);
        $this->allow($request, self::MENU, $this->menus());
        $e = $this->employee($this->user($request), $v['employee'], false);
        $r = $this->current((int) $e->id, $v['year'], false);
        $f = $r ? $this->store->fields($r) : [];

        return $this->ok(['employee' => ['no' => $e->employee_no, 'name' => $e->full_name, 'job_title' => $e->job_title_code, 'job_title_name' => $this->name('/posisi', $e->job_title_code),
            'organization' => $e->department_code, 'organization_name' => $this->name('/department', $e->department_code), 'company' => $e->company_code,
            'join' => $e->join_date, 'resign' => $this->resigned($e) ? $e->resign_date : null],
            // the months that can be entered: worked, not after this month, not paid by the payroll (UAT 13-12-2026)
            // A4-08 (the user, 17-12-2026): from the PPh Start Date, or from the month after the last processed payroll month of the year
            'open_months' => array_values(array_diff($this->workMonths($e, $v['year'], true), $this->paid((int) $e->id, $v['year']))),
            'pph_start' => $this->pphStart($e, $v['year']), 'last_processed' => $this->lastProcessed((int) $e->id, $v['year']),
            'kpp_default' => $this->kppOf($e, $v['year']),
            // the KPP assigned in each month (01..12), the default of a month without its own KPP (the user, 14-12-2026)
            'kpp_months' => $this->kppMonths($e, $v['year']),
            'items' => $this->items(), 'calculated' => self::CALCULATED, 'methods' => self::METHODS, 'paid' => $this->paid((int) $e->id, $v['year']),
            // the months of the record that use the payroll (paid, Link to Payroll = Yes): the Income Master month is not used (B4)
            'payroll_used' => $r ? $this->payrollUsed((int) $e->id, $v['year'], $f['months'] ?? []) : [],
            // UAT 14-12-2026 (3a): Link to Payroll of each month, the months of the record the payroll will still use, and a
            // waiting Personal Data Change of Link to Payroll (it counts only after it is posted)
            'link_months' => $this->linkMonths((int) $e->id, $v['year']),
            'payroll_upcoming' => $r ? $this->upcoming((int) $e->id, $v['year'], $f['months'] ?? []) : [],
            'link_pending' => $this->linkPending((int) $e->id),
            'tax' => $r ? $this->tax((int) $e->id, $v['year'], $f) : (object) [],
            'record' => $r ? ['id' => (int) $r->id, 'status' => $r->status, 'version' => (int) $r->version, 'reason' => (string) ($f['reason'] ?? ''), 'kpp' => (string) ($f['kpp'] ?? ''),
                'kpps' => (object) ($f['kpps'] ?? []), 'netto' => $f['netto'] ?? (object) [], 'gross' => $f['gross'] ?? (object) []] : null]);
    }

    /** Saves the months of one employee and year (a new record or the Open one). */
    public function save(Request $request)
    {
        $v = $request->validate(['employee' => ['required', 'string', 'max:30'], 'year' => ['required', 'regex:/^(19|20)\d{2}$/'], 'version' => ['nullable', 'integer'],
            'reason' => ['nullable', 'string', 'max:300'], 'kpp' => ['nullable', 'string', 'max:30'], 'kpps' => ['nullable', 'array'], 'kpps.*' => ['nullable', 'string', 'max:30'], 'netto' => ['present', 'array'], 'gross' => ['present', 'array']]);
        $me = $this->user($request);

        return $this->ok($this->atomic(function () use ($request, $v, $me) {
            $e = $this->employee($me, $v['employee'], true);
            $this->activeOnly($e);
            $r = $this->current((int) $e->id, $v['year'], true);
            $this->allow($request, self::MENU, $this->menus(), $r ? 'Edit' : 'Add');
            if ($r && $r->status !== 'Open') {
                throw new HrisStop(409, 'STATUS', 'Only an Open record can be changed. Unapprove it first.');
            }
            if ($r && (int) $r->version !== (int) ($v['version'] ?? -1)) {
                throw new HrisStop(409, 'CHANGED', 'Someone else changed this record. Reload it and try again.');
            }
            $amounts = ['netto' => $this->amounts($v['netto'], 'Netto'), 'gross' => $this->amounts($v['gross'], 'Gross Up')];
            $months = $this->months($amounts);
            if (! $months) {
                throw new HrisStop(422, 'EMPTY', 'Fill in at least one amount.');
            }
            // A4-08: a month entered or changed now must be open; a month of the record that did not change, or that the payroll paid with
            // Link to Payroll = Yes (the payroll is used), is kept
            $this->worked($e, $v['year'], array_values(array_diff($this->changed($amounts, $r), $this->payrollUsed((int) $e->id, $v['year'], $months))), true);
            // a month of Link to Payroll = Yes that the payroll paid uses the payroll: the record is kept, the month is not used (B4)
            $used = $this->payrollUsed((int) $e->id, $v['year'], array_merge($months, $r ? ($this->store->fields($r)['months'] ?? []) : []));
            $this->taxClosed((int) $e->id, $v['year'], array_diff(array_merge($months, $r ? ($this->store->fields($r)['months'] ?? []) : []), $used), 'save this record');
            // the KPP of these months, from the KPP master; empty = the KPP of the employee in that year (USER DECISION B, 13-12-2026)
            $kpp = trim((string) ($v['kpp'] ?? '')) ?: $this->kppOf($e, $v['year']);
            if ($kpp !== '' && ! $this->db()->table('master_records')->where('collection', '/kpp')->where('record_key', $kpp)->whereNotIn('status', ['Deleted', 'Inactive'])->exists()) {
                throw new HrisStop(422, 'KPP', 'Choose a KPP of the KPP Master.');
            }
            // the KPP of each month with an amount (the user, 14-12-2026): chosen, else the KPP of the record
            $kpps = [];
            foreach ($months as $m) {
                $k = trim((string) ($v['kpps'][$m] ?? $v['kpps'][(string) (int) $m] ?? '')) ?: $kpp;
                if ($k !== '' && $k !== $kpp && ! $this->db()->table('master_records')->where('collection', '/kpp')->where('record_key', $k)->whereNotIn('status', ['Deleted', 'Inactive'])->exists()) {
                    throw ValidationException::withMessages(['kpps.'.$m => ['Choose a KPP of the KPP Master for '.self::MONTHS[(int) $m - 1].'.']]);
                }
                $kpps[$m] = $k;
            }
            $this->kppChange((int) $e->id, $v['year'], array_diff_key($kpps, array_flip($used)));
            $data = ['year' => $v['year'], 'months' => $months, 'reason' => trim((string) ($v['reason'] ?? '')), 'kpp' => $kpp, 'kpps' => $kpps];
            $key = $e->employee_no.'|'.$v['year'];
            $cols = $this->store->columns(self::COLLECTION, $key, $data, $amounts) + ['employee_id' => $e->id, 'company_code' => $e->company_code,
                'location_code' => $e->physical_location_code, 'department_code' => $e->department_code, 'job_level_code' => $e->job_level_code];
            $now = \App\Services\Hris\HrisTime::now();
            if ($r) {
                $this->saveVersion('module_records', (int) $r->id, (int) $r->version, $cols, $me);
                $id = (int) $r->id;
            } else {
                $id = (int) $this->db()->table('module_records')->insertGetId($cols + ['collection' => self::COLLECTION, 'record_key' => $key, 'record_date' => $v['year'].'-01-01',
                    'status' => 'Open', 'version' => 1, 'created_at' => $now, 'created_by' => $me->id, 'updated_at' => $now, 'updated_by' => $me->id]);
            }
            $this->audit->add(['action' => $r ? 'Edit' : 'Add', 'route' => self::MENU, 'record' => '#'.$id.' '.$e->employee_no.' '.$v['year'],
                'detail' => 'months '.implode(',', $months)], $me);

            // A4-08: the PPh 21 of the months as the payroll calculates it, at once with the save
            return ['id' => $id, 'tax' => $this->tax((int) $e->id, $v['year'], ['kpp' => $kpp, 'kpps' => $kpps] + $amounts)]
                + $this->warning($v['year'], array_values(array_intersect($months, $used)), $this->upcoming((int) $e->id, $v['year'], $months));
        }));
    }

    /** Approve, Unapprove or Cancel one record. */
    public function act(Request $request, int $id, string $action)
    {
        $v = $request->validate(['version' => ['required', 'integer'], 'reason' => ['nullable', 'string', 'max:300']]);
        $button = ['approve' => 'Approve', 'unapprove' => 'Approve', 'cancel' => 'Edit'][$action] ?? throw new HrisStop(404, 'NOT_FOUND', 'This action is not found.');
        $this->allow($request, self::MENU, $this->menus(), $button);
        // the step itself: Unapprove and Cancel were taken for Approve and Edit, the buttons that allow them (fixed UAT 13-12-2026)
        $step = ucfirst($action);
        $me = $this->user($request);

        return $this->ok($this->atomic(function () use ($v, $id, $step, $me) {
            $r = $this->store->query(self::COLLECTION)->where('id', $id)->whereIn('employee_id', $this->scope->employees($me)->select('employees.id'))->lockForUpdate()->first()
                ?? throw new HrisStop(404, 'NOT_FOUND', 'This record is not found.');
            if ((int) $r->version !== (int) $v['version']) {
                throw new HrisStop(409, 'CHANGED', 'Someone else changed this record. Reload it and try again.');
            }
            $need = ['Approve' => 'Open', 'Unapprove' => 'Approved', 'Cancel' => 'Open'][$step];
            if ($r->status !== $need) {
                throw new HrisStop(409, 'STATUS', "Only an $need record can be ".['Approve' => 'approved', 'Unapprove' => 'unapproved', 'Cancel' => 'canceled'][$step].'.');
            }
            $f = $this->store->fields($r);
            // the payroll may have paid one of these months since it was saved: with Link to Payroll = Yes the payroll is used (B4)
            $used = $this->payrollUsed((int) $r->employee_id, (string) $f['year'], $f['months'] ?? []);
            $this->taxClosed((int) $r->employee_id, (string) $f['year'], array_diff($f['months'] ?? [], $used), strtolower($step).' this record');
            if ($step === 'Approve') {
                $e = $this->db()->table('employees')->where('id', $r->employee_id)->first();
                $this->activeOnly($e);
                $this->worked($e, (string) $f['year'], $f['months'] ?? []);
                $this->kppChange((int) $r->employee_id, (string) $f['year'], array_diff_key($this->monthKpps($f), array_flip($used)));
            }
            $reason = trim((string) ($v['reason'] ?? ''));
            if ($step === 'Cancel' && $reason === '') {
                throw new HrisStop(422, 'REASON', 'Fill in the reason.');
            }
            $set = ['status' => ['Approve' => 'Approved', 'Unapprove' => 'Open', 'Cancel' => 'Canceled'][$step]];
            if ($step === 'Cancel') {
                // the key is freed for a new record of the same employee and year; the sealed part is bound to the key
                $key = mb_substr($r->record_key, 0, 160).'~canceled'.$r->id;
                $data = array_diff_key($f, ['netto' => 1, 'gross' => 1]);
                $set += $this->store->columns(self::COLLECTION, $key, ['reason' => $reason] + $data, ['netto' => $f['netto'] ?? [], 'gross' => $f['gross'] ?? []]) + ['record_key' => $key];
            }
            $this->saveVersion('module_records', (int) $r->id, (int) $r->version, $set, $me);
            $no = $this->db()->table('employees')->where('id', $r->employee_id)->value('employee_no');
            $this->audit->add(['action' => $step, 'route' => self::MENU, 'record' => '#'.$r->id.' '.$no.' '.($f['year'] ?? ''), 'detail' => $reason ?: null], $me);

            return ['id' => (int) $r->id, 'status' => $set['status']] + ($step === 'Approve' ? $this->warning((string) $f['year'], $used, $this->upcoming((int) $r->employee_id, (string) $f['year'], $f['months'] ?? [])) : []);
        }));
    }

    /**
     * The PPh 21 of each month of the record as the payroll calculates it (TER, Gross Up, the yearly tax in December or the
     * termination month); an Open record is shown as if it were approved. @return array<string, array> month (01..12) => tax
     */
    private function tax(int $employeeId, string $year, array $fields): array
    {
        $data = app(PayrollData::class)->load([$employeeId], $year);
        $data->useIncome($employeeId, IncomeMaster::byMonth($fields, $year), (string) ($fields['kpp'] ?? ''), IncomeMaster::kpps($fields, $year));
        $out = [];
        foreach ((new Engine($data))->incomeTax($employeeId, $year) as $p => $row) {
            $out[substr($p, 5, 2)] = Q::plain(['bruto' => Q::round($row['bruto']), 'allow' => Q::round($row['allow']), 'iur' => Q::round($row['iur']), 'pph' => Q::round($row['pph']),
                'rate' => $row['rate'], 'final' => $row['final'], 'reason' => $row['reason'] ?? null, 'year' => $row['year'] ?? null]);
        }

        return $out;
    }

    private function menus(): array
    {
        return $this->schema->menus(self::MENU)['open'];
    }

    private function employee(object $me, string $no, bool $lock): object
    {
        $q = $this->scope->employees($me)->where('employees.employee_no', $no);

        return ($lock ? $q->lockForUpdate() : $q)->first(['employees.*']) ?? throw new HrisStop(422, 'EMPLOYEE', 'This employee is not found.');
    }

    private function current(int $employeeId, string $year, bool $lock): ?object
    {
        $q = $this->store->query(self::COLLECTION)->where('employee_id', $employeeId)->where('record_date', $year.'-01-01')->where('status', '<>', 'Canceled');

        return ($lock ? $q->lockForUpdate() : $q)->first();
    }

    /** @return array<int, string> the months (01..12) of the year with a Salary result of the payroll */
    private function paid(int $employeeId, string $year): array
    {
        return $this->db()->table('payroll_results as r')->join('payroll_runs as p', 'p.id', '=', 'r.run_id')->where('p.type', 'Salary')->where('r.employee_id', $employeeId)
            ->where('r.status', '<>', 'Replaced')->where('p.period', 'like', $year.'-%')->distinct()->orderBy('p.period')->pluck('p.period')->map(fn ($p) => substr((string) $p, 5, 2))->values()->all();
    }

    /**
     * The user, 11-12-2026: no change that makes a processed or posted payroll inconsistent. The income of a month counts in the
     * PPh 21 of that month (TER) and in the yearly (final) tax: December, the resign month, or a month that closed the tax period
     * (a move to another company). So Save, Approve, Unapprove and Cancel are refused when one of those months is processed or
     * posted. A posted TER month in between does not use the income of another month, so it does not refuse (December 2026: the
     * income of January to April of 33 employees who came in May, while May to November are posted; the user 13-12-2026).
     */
    private function taxClosed(int $employeeId, string $year, array $months, string $what): void
    {
        $months = array_filter(array_map(fn ($m) => sprintf('%02d', (int) $m), $months), fn ($m) => $m >= '01' && $m <= '12');
        if (! $months) {
            return;
        }
        $lock = app(\App\Services\Hris\PayrollMonthLock::class);
        $all = $lock->employee($employeeId, $year.'-'.min($months), $year.'-12');
        $e = $this->db()->table('employees')->where('id', $employeeId)->first(['resign_date', 'join_date']);
        $final = [$year.'-12' => true];
        if ($e && $this->resigned($e) && str_starts_with((string) $e->resign_date, $year)) {
            $final[substr((string) $e->resign_date, 0, 7)] = true;
        }
        $own = array_flip(array_map(fn ($m) => $year.'-'.$m, $months));
        // the other processed months: refused when their result is a final tax (a move to another company closed the period)
        $other = array_keys(array_diff_key($all, $own, $final));
        if ($other) {
            $vault = app(\App\Services\Hris\SalaryVault::class);
            foreach ($this->db()->table('payroll_results as r')->join('payroll_runs as p', 'p.id', '=', 'r.run_id')->where('r.employee_id', $employeeId)->where('p.type', 'Salary')
                ->whereIn('p.period', $other)->whereIn('r.status', ['Processed', 'Posted'])->get(['r.employee_id', 'r.totals_encrypted', 'p.period']) as $r) {
                $t = json_decode($vault->open(\App\Services\Hris\SalaryVault::purpose('payroll_results.totals', $r->employee_id), $r->totals_encrypted), true);
                if (! empty($t['final'])) {
                    $final[$r->period] = true;
                }
            }
        }
        $hit = array_filter($all, fn ($s, $p) => isset($own[$p]) || isset($final[$p]), ARRAY_FILTER_USE_BOTH);
        if ($why = $lock->message($hit, $what)) {
            throw new HrisStop(409, 'PAYROLL_PROCESSED', $why);
        }
    }

    /** A resign date counts when it is not before the join date (a rehire keeps an old one). */
    private function resigned(object $e): bool
    {
        return $e->resign_date !== null && (string) $e->resign_date >= (string) $e->join_date;
    }

    /**
     * @return array<int, string> the months (01..12) of the year in which the employee worked, up to this month: from the PPh Start Date
     * (PPh-21 Employee Define; else the join date). With $payroll (A4-08, the user 17-12-2026) only the months after the last month of
     * the year with a processed salary result of the employee.
     */
    private function workMonths(object $e, string $year, bool $payroll = false): array
    {
        $today = substr(\App\Services\Hris\HrisTime::today(), 0, 7);
        $start = $this->pphStart($e, $year) ?? (string) $e->join_date;
        $after = $payroll ? (string) $this->lastProcessed((int) $e->id, $year) : '';
        $out = [];
        for ($k = 1; $k <= 12; $k++) {
            $p = sprintf('%s-%02d', $year, $k);
            if ($p <= $today && $p > $after && $start <= Rules::last($p) && (! $this->resigned($e) || (string) $e->resign_date >= $p.'-01')) {
                $out[] = sprintf('%02d', $k);
            }
        }

        return $out;
    }

    /**
     * UAT 13-12-2026: an employee who resigned is refused, unless the months entered are months the employee worked; a month
     * after this month has nothing to enter yet.
     */
    private function worked(?object $e, string $year, array $months, bool $payroll = false): void
    {
        if ($e === null) {
            throw new HrisStop(422, 'EMPLOYEE', 'This employee is not found.');
        }
        $bad = array_values(array_diff($months, $this->workMonths($e, $year)));
        $last = $payroll ? $this->lastProcessed((int) $e->id, $year) : null;
        if (! $bad && $last !== null && ($early = array_values(array_filter($months, fn ($m) => $year.'-'.$m <= $last)))) {
            throw new HrisStop(422, 'PAYROLL_DONE', 'The payroll of this employee is processed up to '.date('F Y', strtotime($last.'-01')).': enter only months after it (month '
                .implode(', ', $early).' cannot be entered).');
        }
        if (! $bad) {
            return;
        }
        $today = substr(\App\Services\Hris\HrisTime::today(), 0, 7);
        $future = array_values(array_filter($bad, fn ($m) => $year.'-'.$m > $today));
        if ($future) {
            throw new HrisStop(422, 'FUTURE', 'Month '.implode(', ', $future).' of '.$year.' has not come yet. Enter only months up to this month.');
        }
        $start = $this->pphStart($e, $year);
        throw new HrisStop(422, 'NOT_ACTIVE', 'The employee did not work in month '.implode(', ', $bad).' of '.$year.' ('.($start !== null ? 'PPh Start Date '.$start : 'joined '.$e->join_date)
            .($this->resigned($e) ? ', resigned '.$e->resign_date : '').'). Enter only months in which the employee was active.');
    }

    /** @return array<string, string> month (01..12) => the KPP of that month of a saved record (an old record: the KPP of the record) */
    private function monthKpps(array $f): array
    {
        $out = [];
        foreach (IncomeMaster::kpps($f, (string) ($f['year'] ?? '')) as $p => $k) {
            $out[substr($p, 5, 2)] = $k;
        }

        return $out;
    }

    /** @return array<string, string> month (01..12) => the KPP assigned on the last day of the month (blank before the first KPP) */
    private function kppMonths(object $e, string $year): array
    {
        $rows = $this->db()->table('employee_assignments')->where('employee_id', $e->id)->where('type', 'KPP')->where('is_active', true)->orderBy('effective_from')->orderBy('id')
            ->get(['code', 'effective_from'])->map(fn ($a) => ['code' => (string) $a->code, 'from' => $a->effective_from])->all();
        $out = [];
        for ($k = 1; $k <= 12; $k++) {
            $out[sprintf('%02d', $k)] = (string) (PayrollData::pick($rows, Rules::last(sprintf('%s-%02d', $year, $k)))['code'] ?? '');
        }

        return $out;
    }

    /**
     * The user, 14-12-2026: the KPP of an Income Master month may differ from the KPP of the month processed before it (a salary
     * result of the payroll, Processed or Posted) only when the PPh 21 of that old KPP is finalized: the result has the final
     * tax, or a PPh21 Final (Final Tax result, posted) closes it. An Income Master month before it in the same record needs
     * nothing: the tax engine makes the month before a KPP change final itself (PayrollData::periodEnd).
     *
     * @param  array<string, string>  $kpps  month (01..12) => KPP of the months that use this record
     */
    private function kppChange(int $employeeId, string $year, array $kpps): void
    {
        $kpps = array_filter($kpps, fn ($k) => $k !== '');
        if (! $kpps) {
            return;
        }
        ksort($kpps);
        $vault = app(\App\Services\Hris\SalaryVault::class);
        $results = $this->db()->table('payroll_results as r')->join('payroll_runs as p', 'p.id', '=', 'r.run_id')->where('p.type', 'Salary')->where('r.employee_id', $employeeId)
            ->whereIn('r.status', ['Processed', 'Posted'])->where('p.period', 'like', $year.'-%')->orderBy('p.period')->get(['r.employee_id', 'r.totals_encrypted', 'p.period'])
            ->keyBy(fn ($r) => substr((string) $r->period, 5, 2));
        $finals = $this->db()->table('payroll_results as r')->join('payroll_runs as p', 'p.id', '=', 'r.run_id')->where('p.type', 'Final Tax')->where('r.employee_id', $employeeId)
            ->where('r.status', 'Posted')->where('p.period', 'like', $year.'-%')->pluck('p.period')->map(fn ($p) => (string) $p)->all();
        $assigned = null;
        foreach ($kpps as $m => $now) {
            // the month processed before it: an Income Master month of this record is final by the engine
            for ($k = (int) $m - 1; $k >= 1 && ! isset($kpps[sprintf('%02d', $k)]) && ! isset($results[sprintf('%02d', $k)]); $k--);
            $q = sprintf('%02d', $k);
            if ($k < 1 || isset($kpps[$q])) {
                continue;
            }
            $t = json_decode((string) $vault->open(\App\Services\Hris\SalaryVault::purpose('payroll_results.totals', $employeeId), $results[$q]->totals_encrypted), true) ?: [];
            if (! isset($t['kpp'])) {
                $assigned ??= $this->kppMonths($this->db()->table('employees')->where('id', $employeeId)->first(['id']), $year);
            }
            $old = trim((string) ($t['kpp'] ?? $assigned[$q] ?? ''));
            $closed = ! empty($t['final']) || array_filter($finals, fn ($p) => $p >= $year.'-'.$q && $p < $year.'-'.$m);
            if ($old !== '' && $old !== $now && ! $closed) {
                throw ValidationException::withMessages(['kpps.'.$m => ["The KPP changes from $old in ".self::MONTHS[(int) $m - 1]." $year: finalize the PPh 21 of $old first (PPh21 Final)."]]);
            }
        }
    }

    /** The KPP of the employee in the year: as assigned on the last day of the year, or of the resign date in that year. */
    private function kppOf(object $e, string $year): string
    {
        $date = $year.'-12-31';
        if ($this->resigned($e) && (string) $e->resign_date < $date) {
            $date = (string) $e->resign_date;
        }
        $rows = $this->db()->table('employee_assignments')->where('employee_id', $e->id)->where('type', 'KPP')->where('is_active', true)->orderBy('effective_from')->orderBy('id')
            ->get(['code', 'effective_from'])->map(fn ($a) => ['code' => (string) $a->code, 'from' => $a->effective_from])->all();

        return (string) (PayrollData::pick($rows, $date)['code'] ?? '');
    }

    /**
     * Link to Payroll of PPh-21 Employee Define on the last day of month $m (1-12 or YYYY-MM), the user B4 14-12-2026:
     * Yes = the month uses the Monthly Salary Process; No = the month uses the PPh-21 Income Master. No record = Yes.
     */
    private function linked(int $employeeId, string $year, int|string $m): bool
    {
        $p = is_int($m) || strlen((string) $m) <= 2 ? sprintf('%s-%02d', $year, (int) $m) : (string) $m;
        $last = date('Y-m-t', strtotime($p.'-01'));
        $r = $this->db()->table('employee_assignments')->where('employee_id', $employeeId)->where('type', 'LINK_PAYROLL')->where('is_active', true)
            ->where('effective_from', '<=', $last)->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $last))->orderByDesc('effective_from')->orderByDesc('id')->value('code');

        return $r !== 'No';
    }

    /** @return array<int, string> the months (01..12) of $months paid by the payroll with Link to Payroll = Yes: the payroll is used */
    private function payrollUsed(int $employeeId, string $year, array $months): array
    {
        $m = array_map(fn ($x) => sprintf('%02d', (int) $x), $months);

        return array_values(array_unique(array_filter(array_intersect($m, $this->paid($employeeId, $year)), fn ($x) => $this->linked($employeeId, $year, $x))));
    }

    /**
     * UAT 14-12-2026 (3a): the months of $months with Link to Payroll = Yes that the payroll has not paid yet and whose salary
     * payroll is not posted: when that payroll is processed it uses the Monthly Salary Process, and this Income Master month is
     * not used (December 2026: an Income Master of December was approved, the payroll of December then used the payroll).
     *
     * @return array<int, string> months (01..12)
     */
    private function upcoming(int $employeeId, string $year, array $months): array
    {
        $m = array_values(array_diff(array_map(fn ($x) => sprintf('%02d', (int) $x), $months), $this->paid($employeeId, $year)));
        if (! $m) {
            return [];
        }
        $posted = $this->db()->table('payroll_runs')->where('type', 'Salary')->where('status', 'Posted')->whereIn('period', array_map(fn ($x) => $year.'-'.$x, $m))
            ->pluck('period')->map(fn ($p) => substr((string) $p, 5, 2))->all();

        return array_values(array_filter(array_diff($m, $posted), fn ($x) => $this->linked($employeeId, $year, $x)));
    }

    /** @return array<string, string> month (01..12) => Link to Payroll (Yes / No) on the last day of the month */
    private function linkMonths(int $employeeId, string $year): array
    {
        $out = [];
        for ($k = 1; $k <= 12; $k++) {
            $out[sprintf('%02d', $k)] = $this->linked($employeeId, $year, $k) ? 'Yes' : 'No';
        }

        return $out;
    }

    /** The number of a Personal Data Change of the employee that waits (Open or Approved) with a change of Link to Payroll, else null. */
    private function linkPending(int $employeeId): ?string
    {
        $sensitive = app(\App\Services\Hris\SensitiveData::class);
        foreach ($this->db()->table('personal_data_changes')->where('employee_id', $employeeId)->whereIn('status', ['Open', 'Approved'])->get(['number', 'changes_encrypted']) as $c) {
            foreach (json_decode((string) $sensitive->open('personal_data_change:'.$employeeId, $c->changes_encrypted), true) ?: [] as $x) {
                if (($x['kind'] ?? '') === 'LINK_PAYROLL') {
                    return (string) $c->number;
                }
            }
        }

        return null;
    }

    /** @return array{warning?: string, payroll_months?: array<int, string>, upcoming_months?: array<int, string>} */
    private function warning(string $year, array $months, array $upcoming = []): array
    {
        $out = [];
        $text = [];
        if ($months) {
            sort($months);
            $out['payroll_months'] = array_values($months);
            $text[] = 'Link to Payroll is Yes: month '.implode(', ', $months).' of '.$year.' uses the Monthly Salary Process (payroll), so the PPh-21 Income Master of that month is not used.';
        }
        if ($upcoming) {
            sort($upcoming);
            $out['upcoming_months'] = array_values($upcoming);
            $text[] = 'Link to Payroll is Yes in month '.implode(', ', $upcoming).' of '.$year.': when the payroll of that month is processed it uses the Monthly Salary Process, not this PPh-21 Income Master.'
                .' To use the Income Master, set Link to Payroll = No in PPh-21 Employee Define (and post the Personal Data Change) before that payroll is processed.';
        }

        return $out + ($text ? ['warning' => implode(' ', $text)] : []);
    }

    /**
     * UAT 14-12-2026 (3e): the records of a year with the calculated PPh 21 for Save to Excel: per record and month the KPP,
     * Link to Payroll, the amounts per PPh item and method, the calculated Tunjangan PPh (02), bruto, pension and PPh 21 as the
     * payroll calculates them (an Open record as if it were approved). Only with the Export right of the menu.
     */
    public function export(Request $request)
    {
        $v = $request->validate(['year' => ['required', 'regex:/^(19|20)\d{2}$/']]);
        $this->allow($request, self::MENU, $this->menus(), 'Export');
        $me = $this->user($request);
        $recs = $this->store->query(self::COLLECTION)->join('employees as e', 'e.id', '=', 'module_records.employee_id')->where('module_records.record_date', $v['year'].'-01-01')
            ->whereIn('module_records.employee_id', $this->scope->employees($me)->select('employees.id'))->orderBy('e.employee_no')
            ->get(['module_records.*', 'e.employee_no', 'e.full_name']);
        $live = $recs->where('status', '<>', 'Canceled');
        $data = $live->isEmpty() ? null : app(PayrollData::class)->load($live->pluck('employee_id')->map(fn ($x) => (int) $x)->unique()->values()->all(), $v['year']);
        $out = [];
        foreach ($recs as $r) {
            $f = $this->store->fields($r);
            $id = (int) $r->employee_id;
            $by = IncomeMaster::byMonth($f, $v['year']);
            $kpps = IncomeMaster::kpps($f, $v['year']);
            $tax = [];
            if ($data && $r->status !== 'Canceled') {
                $data->useIncome($id, $by, (string) ($f['kpp'] ?? ''), $kpps);
                $tax = (new Engine($data))->incomeTax($id, $v['year']);
            }
            $used = array_flip($r->status === 'Canceled' ? [] : $this->payrollUsed($id, $v['year'], $f['months'] ?? []));
            $months = [];
            foreach ($by as $p => $m) {
                $mm = substr($p, 5, 2);
                $t = $tax[$p] ?? null;
                $months[] = ['month' => $mm, 'kpp' => $kpps[$p] ?? '', 'link' => $this->linked($id, $v['year'], $mm) ? 'Yes' : 'No', 'uses' => isset($used[$mm]) ? 'Payroll' : 'Income Master',
                    'netto' => (object) $m['netto'], 'gross' => (object) $m['gross'],
                    'tax' => $t ? Q::plain(['bruto' => Q::round($t['bruto']), 'allow' => Q::round($t['allow']), 'iur' => Q::round($t['iur']), 'pph' => Q::round($t['pph']), 'rate' => $t['rate'],
                        'final' => $t['final'], 'reason' => $t['reason'] ?? null]) : null];
            }
            $out[] = ['employee_no' => $r->employee_no, 'full_name' => $r->full_name, 'year' => $v['year'], 'status' => $r->status, 'kpp' => (string) ($f['kpp'] ?? ''),
                'reason' => (string) ($f['reason'] ?? ''), 'months' => $months];
        }
        $this->atomic(fn () => $this->audit->add(['action' => 'Export', 'route' => self::MENU, 'record' => 'PPh-21 Income Master '.$v['year'], 'detail' => count($out).' record(s)'], $me));

        return $this->ok(['items' => $this->items(), 'rows' => $out]);
    }

    /**
     * A4-08 (the user, 17-12-2026): the PPh Start Date of the year: the start of the PPh method (PPh-21 Employee Define) that runs in
     * the year, the earliest when there are more; 1 January when it started before the year. Null without a PPh method in the year.
     */
    private function pphStart(object $e, string $year): ?string
    {
        $from = $this->db()->table('employee_assignments')->where('employee_id', $e->id)->where('type', 'PPH_TEMPLATE')->where('is_active', true)
            ->where('effective_from', '<=', $year.'-12-31')->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $year.'-01-01'))->min('effective_from');

        return $from === null ? null : max(substr((string) $from, 0, 10), $year.'-01-01');
    }

    /** @return string|null the last month (YYYY-MM) of the year with a salary result of the employee that is processed or posted */
    private function lastProcessed(int $employeeId, string $year): ?string
    {
        $p = $this->db()->table('payroll_results as r')->join('payroll_runs as p', 'p.id', '=', 'r.run_id')->where('p.type', 'Salary')->where('r.employee_id', $employeeId)
            ->whereIn('r.status', ['Processed', 'Posted'])->where('p.period', 'like', $year.'-%')->max('p.period');

        return $p === null ? null : (string) $p;
    }

    /** @return array<int, string> the months (01..12) whose amounts differ from the record $r (every month with an amount for a new record) */
    private function changed(array $amounts, ?object $r): array
    {
        $old = $r ? $this->store->fields($r) : [];
        $out = [];
        for ($i = 0; $i < 12; $i++) {
            foreach (['netto', 'gross'] as $k) {
                foreach (array_unique(array_merge(array_keys($amounts[$k] ?? []), array_keys((array) ($old[$k] ?? [])))) as $code) {
                    $a = $amounts[$k][$code][$i] ?? null;
                    $b = ((array) ($old[$k][$code] ?? []))[$i] ?? null;
                    if (($a === null ? null : (int) $a) !== ($b === null || $b === '' ? null : (int) $b)) {
                        $out[$i] = sprintf('%02d', $i + 1);
                    }
                }
            }
        }

        return array_values($out);
    }

    /** B5, the user 14-12-2026: only an Active employee can have a PPh-21 Income Master record. */
    private function activeOnly(?object $e): void
    {
        if ($e === null || (string) ($e->employment_status ?? '') !== 'Active') {
            throw new HrisStop(422, 'EMPLOYEE', 'Only active employees can have a PPh-21 Income Master record.');
        }
    }

    /** @return array<string, array<int, int|null>> per PPh item the 12 months; a calculated item or an unknown item is refused */
    private function amounts(array $in, string $label): array
    {
        $out = [];
        foreach ($in as $code => $months) {
            $code = (string) $code;
            if (! in_array($code, self::INPUT, true) || in_array($code, self::CALCULATED, true)) {
                throw new HrisStop(422, 'ITEM', "PPh item $code cannot be entered ($label).");
            }
            if (! is_array($months) || count($months) > 12) {
                throw new HrisStop(422, 'MONTHS', "PPh item $code ($label) needs 12 months.");
            }
            $row = array_fill(0, 12, null);
            foreach (array_values($months) as $i => $x) {
                if ($x === null || $x === '') {
                    continue;
                }
                if (filter_var($x, FILTER_VALIDATE_INT) === false || (int) $x < 0 || (int) $x > 999999999999) {
                    throw new HrisStop(422, 'AMOUNT', "Use a whole amount of 0 or more in PPh item $code ($label), month ".($i + 1).'.');
                }
                $row[$i] = (int) $x;
            }
            if (array_filter($row, fn ($x) => $x !== null)) {
                $out[$code] = $row;
            }
        }
        ksort($out);

        return $out;
    }

    /** @return array<int, string> the months (01..12) with an amount */
    private function months(array $amounts): array
    {
        $m = [];
        foreach ($amounts as $items) {
            foreach ($items as $row) {
                foreach ($row as $i => $x) {
                    if ($x !== null) {
                        $m[$i] = sprintf('%02d', $i + 1);
                    }
                }
            }
        }
        ksort($m);

        return array_values($m);
    }

    /** @return array<int, array{code: string, name: string}> */
    private function items(): array
    {
        $names = $this->db()->table('master_records')->where('collection', '/komponen_pph')->where('status', '<>', 'Deleted')->whereIn('record_key', self::INPUT)
            ->get(['record_key', 'data'])->mapWithKeys(fn ($r) => [$r->record_key => (string) (json_decode((string) $r->data, true)['nama'] ?? '')])->all();

        return array_values(array_map(fn ($c) => ['code' => $c, 'name' => $names[$c] ?? ''], array_values(array_filter(self::INPUT, fn ($c) => isset($names[$c])))));
    }

    private function name(string $collection, ?string $code): string
    {
        if ($code === null || $code === '') {
            return '';
        }
        $d = json_decode((string) $this->db()->table('master_records')->where('collection', $collection)->where('record_key', $code)->value('data'), true) ?: [];

        return (string) ($d['nama'] ?? $d['name'] ?? $d['nama_posisi'] ?? $d['nama_department'] ?? '');
    }
}
