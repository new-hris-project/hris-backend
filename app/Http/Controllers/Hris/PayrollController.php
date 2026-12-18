<?php

namespace App\Http\Controllers\Hris;

use App\Services\Hris\AccessService;
use App\Services\Hris\AuditService;
use App\Services\Hris\EmployeeScope;
use App\Services\Hris\Payroll\FinalTaxService;
use App\Services\Hris\Payroll\PayrollService;
use App\Services\Hris\Payroll\Q;
use App\Services\Hris\Payroll\WageType;
use App\Services\Hris\SalaryVault;
use App\Services\Hris\SchemaService;
use App\Services\Hris\SensitiveData;
use App\Services\Hris\SessionService;
use Illuminate\Http\Request;

/** Monthly Salary, THR and PPh21 Final. The services check the status and the data scope; amounts are never in the audit. */
class PayrollController extends HrisController
{
    private const MENU = ['Salary' => '/payroll_process', 'THR' => '/bonus_thr'];

    private const FINAL = '/pph_correction';

    /** Monthly Salary Terminated Employee (the user, 12-12-2026) */
    private const TERMINATED = '/terminated_salary';

    /** action => button */
    private const ACTIONS = ['post' => 'Post', 'unpost' => 'Unpost', 'ungenerate' => 'Unpost', 'recalculate' => 'Add', 'transfer' => 'Post', 'cancel-transfer' => 'Unpost', 'pay' => 'Post', 'cancel-payment' => 'Unpost'];

    public function __construct(SessionService $sessions, AuditService $audit, AccessService $access, private EmployeeScope $scope,
        private SchemaService $schema, private PayrollService $payroll, private FinalTaxService $final, private SalaryVault $vault, private SensitiveData $sensitive)
    {
        parent::__construct($sessions, $audit, $access);
    }

    /**
     * The employees of a month that are not calculated yet (the Generate tab): in the data scope, eligible for the month by
     * the payroll rules (join, cut-off and resign dates), without a result in the run of that month.
     */
    /**
     * The check of the payroll rules for one month (the menu "Performance Allowance, Prorate & Leave Travel Check"):
     * per calculated employee the share of the month, the part carried from the month before, the TP / IK rate,
     * the warning-letter deduction and the amounts that were paid.
     */
    public function ruleCheck(Request $request)
    {
        $v = $request->validate(['period' => ['required', 'date_format:Y-m']]);
        $this->may($request, 'Salary');
        $run = $this->db()->table('payroll_runs')->where('type', 'Salary')->where('period', $v['period'])->first();
        if (! $run) {
            return $this->ok(['run' => null, 'rows' => []]);
        }
        $results = $this->visible($request, $run)->orderBy('e.employee_no')->get(['payroll_results.*', 'e.employee_no', 'e.full_name', 'e.join_date as e_join', 'e.resign_date as e_resign']);
        // only the employees of the month, not every employee of the years (load test 13-12-2026: 19,214 employees loaded
        // for 3,198 results took 18 s and 718 MB of the 768 MB limit)
        $data = app(\App\Services\Hris\Payroll\PayrollData::class)->load($results->pluck('employee_id')->map(fn ($x) => (int) $x)->unique()->values()->all(), substr($v['period'], 0, 4));
        $rules = $data->rules;
        $out = [];
        foreach ($results as $r) {
            $t = $this->payroll->totals($r);
            $paid = [];
            foreach ($t['comp'] ?? [] as $x) {
                $code = (string) ($x[2] ?? $x[0]);
                $paid[$code] = Q::add($paid[$code] ?? 0, $x[1]);
            }
            $pr = $t['pr'] ?? [];
            try {
                $e = $data->employee((int) $r->employee_id, $v['period']);
                $tpRate = Q::text($data->allowanceRate($e, $v['period'], 'tp'));
                $ikRate = Q::text($data->allowanceRate($e, $v['period'], 'ik'));
                $warn = Q::text($rules->warning($data->warnings((int) $r->employee_id), $v['period']));
            } catch (\Throwable) {
                $tpRate = $ikRate = $warn = null;
            }
            $out[] = ['employee_no' => $r->employee_no, 'full_name' => $r->full_name, 'join_date' => $r->join_date ?? ($run->is_historical ? $r->e_join : null), 'resign_date' => $r->resign_date ?? ($run->is_historical ? $r->e_resign : null), 'status' => $r->status,
                'share' => Q::text(Q::n($pr['now'] ?? 1)), 'carry' => Q::text(Q::n($pr['carry'] ?? 0)), 'deferred' => (bool) ($pr['deferred'] ?? false),
                'tp_rate' => $tpRate, 'ik_rate' => $ikRate, 'warning' => $warn,
                'tp' => Q::text($paid[$rules->tp] ?? 0), 'ik' => Q::text($paid[$rules->ik] ?? 0), 'bpc' => Q::text($paid[$rules->policy['bpc_code'] ?? 'I15'] ?? 0)];
        }

        return $this->ok(['run' => ['id' => $run->id, 'code' => $run->code, 'status' => $run->status], 'rows' => $out]);
    }

    /**
     * The monthly amounts by code of the items by criteria for one employee's current job at a date, for the
     * Individual Salary Changes form (the amounts of Salary by Criteria are encrypted, so the page cannot work
     * them out itself; the user, 03-12-2026). Only for who may open that form and sees the employee.
     */
    public function criteria(Request $request)
    {
        $v = $request->validate(['employee_no' => ['required', 'string', 'max:30'], 'date' => ['required', 'date_format:Y-m-d'], 'template' => ['nullable', 'string', 'max:30']]);
        $name = '/trn_personal_salary';
        $menus = $this->schema->transaction($name)['menus'] ?? $this->schema->menus($name);
        $this->allow($request, $name, $menus['open']);
        $id = $this->scope->employees($this->user($request))->where('employees.employee_no', $v['employee_no'])->value('employees.id')
            ?? throw new HrisStop(404, 'NOT_FOUND', 'The employee is not found.');
        $p = substr($v['date'], 0, 7);
        $before = date('Y-m', strtotime($p.'-01 -1 month'));
        // the job before the change (end of the month before) and from the effective date: a posted PCN counts by its
        // effective date, a PCN still In Progress or Approved up to that date gives the new job too (the user, 03-12-2026:
        // the current salary must read the old golongan and the new salary the new one)
        $old = $this->criteriaAt($id, $before, null, (string) ($v['template'] ?? ''), $v['date'], $sk);
        $pending = $this->db()->table('transactions')->where('employee_id', $id)->where('type', '/employee_movement')->whereIn('status', ['Open', 'Approved'])
            ->where('effective_date', '<=', $v['date'])->orderByDesc('effective_date')->orderByDesc('id')->value('data');
        $new = $this->criteriaAt($id, $p, $pending ? json_decode((string) $pending, true) : null, (string) ($v['template'] ?? ''), null, $sk);

        // sk: the items by criteria paid from the salary decision; the form saves their new amount in the salary decision
        return $this->ok(['items' => (object) $old, 'new' => (object) $new, 'sk' => $sk]);
    }

    /**
     * The items by criteria of the job of employee $id at the end of month $p, with the proposed job of a PCN not posted yet.
     * An item paid from the salary decision (Paid from Salary Decision = Yes) has as current amount ($current = the effective
     * date) the amount of the salary decision in force the day before, and as new amount ($current = null) what Salary by
     * Criteria maps to the job (UAT 11-12-2026: I08 showed 0 although the current salary has it).
     */
    private function criteriaAt(int $id, string $p, ?array $pcn, string $template, ?string $current, ?array &$sk = null): array
    {
        $data = app(\App\Services\Hris\Payroll\PayrollData::class)->load([$id], substr($p, 0, 4));
        $e = $data->employee($id, $p);
        $job = ['company' => $e['company'], 'location' => $e['location'], 'payroll_location' => $e['payroll_location'] ?? '', 'department' => $e['department'], 'title' => $e['title'], 'level' => $e['level'], 'type' => $e['type']];
        foreach (['company' => 'after_company', 'location' => 'after_location', 'payroll_location' => 'after_payroll_location', 'department' => 'after_department', 'title' => 'after', 'level' => 'after_level', 'type' => 'after_type'] as $k => $f) {
            if (is_array($pcn) && is_string($pcn[$f] ?? null) && $pcn[$f] !== '') {
                $job[$k] = $pcn[$f];
            }
        }
        $items = array_values(array_filter(array_map('trim', explode(',', (string) ($data->master('/template_gaji', $template)['tpl_items'] ?? '')))));
        $out = [];
        $engine = new \App\Services\Hris\Payroll\Engine($data);
        foreach ($engine->criteriaOfJob(array_map(fn ($x) => (string) $x, $job), $items, $p) as $code => $amount) {
            $out[$code] = Q::text($amount);
        }
        $codes = array_values(array_unique(array_column(array_filter($data->criteria($p), fn (array $h) => $h['sk'] && $h['by']), 'code')));
        $sk = array_values(array_unique(array_merge($sk ?? [], $codes)));
        if ($current !== null) {
            $now = app(\App\Services\Hris\SalaryService::class)->at($id, date('Y-m-d', strtotime($current.' -1 day')))['items'];
            foreach ($codes as $code) {
                if (is_numeric($now[$code] ?? null) && (float) $now[$code] != 0) {
                    $out[$code] = (string) $now[$code];
                }
            }
        } elseif ($codes) {
            $mapped = $engine->criteriaMapped(array_map(fn ($x) => (string) $x, $job + ['poh' => (string) ($e['poh'] ?? '')]), $p);
            foreach ($codes as $code) {
                if (isset($mapped[$code])) {
                    $out[$code] = Q::text($mapped[$code]);
                }
            }
        }

        return $out;
    }

    public function candidates(Request $request)
    {
        $v = $request->validate(['period' => ['required', 'date_format:Y-m']]);
        $this->may($request, 'Salary');
        $data = app(\App\Services\Hris\Payroll\PayrollData::class)->load([], substr($v['period'], 0, 4));
        $run = $this->db()->table('payroll_runs')->where('type', 'Salary')->where('period', $v['period'])->first(['id']);
        $done = $run ? $this->payroll->results($run)->pluck('employee_id')->flip()->all() : [];
        $out = [];
        foreach ($this->scope->employees($this->user($request))->orderBy('employees.employee_no')->get(['employees.id', 'employees.employee_no', 'employees.full_name', 'employees.company_code',
            'employees.department_code', 'employees.job_title_code', 'employees.job_level_code', 'employees.physical_location_code', 'employees.join_date', 'employees.resign_date', 'employees.employment_status']) as $e) {
            if (isset($done[$e->id])) {
                continue;
            }
            if ($data->rules->eligible(['join' => $e->join_date, 'resign' => $e->resign_date, 'active' => $e->employment_status === 'Active'], $v['period'])) {
                $out[] = ['employee_id' => $e->id, 'employee_no' => $e->employee_no, 'full_name' => $e->full_name, 'company_code' => $e->company_code, 'department_code' => $e->department_code,
                    'job_title_code' => $e->job_title_code, 'job_level_code' => $e->job_level_code, 'location_code' => $e->physical_location_code, 'join_date' => $e->join_date, 'resign_date' => $e->resign_date];
            }
        }

        return $this->ok($out);
    }

    public function index(Request $request)
    {
        $v = $request->validate(['type' => ['required', 'in:Salary,THR']]);
        $this->may($request, $v['type']);
        $runs = $this->db()->table('payroll_runs')->where('type', $v['type'])->orderByDesc('period')->orderBy('code')->get([...$this->columns(), 'settings_encrypted'])
            ->map(fn ($r) => $this->payroll->withStatus($r));
        $count = $this->db()->table('payroll_results as r')->whereIn('r.run_id', $runs->pluck('id'))->where('r.status', '<>', 'Replaced')
            ->whereIn('r.employee_id', $this->scope->employees($this->user($request))->select('employees.id'))
            ->groupBy('r.run_id')->selectRaw("r.run_id, COUNT(*) n, SUM(r.status = 'Posted') posted")->get()->keyBy('run_id');

        // a THR run shows the choices of its Generate: Service Period by, proportional days, PPh 21, payment (findings of THR, 12-12-2026)
        $opt = fn ($r) => $r->type === 'THR' ? ['thr_opt' => array_intersect_key($this->payroll->runOpt($r), array_flip(['by', 'days', 'pph', 'pay', 'pct']))] : [];
        $plain = fn ($r) => $this->withParts($r, array_diff_key((array) $r, ['settings_encrypted' => 1]));

        // a migrated run whose results were all set aside (Replaced; THR of the old HRIS, 12-12-2026) is not shown as a process
        $runs = $runs->filter(fn ($r) => ! $r->is_historical || isset($count[$r->id]))->values();

        return $this->ok($runs->map(fn ($r) => $plain($r) + ['employees' => (int) ($count[$r->id]->n ?? 0), 'posted' => (int) ($count[$r->id]->posted ?? 0)] + $opt($r)));
    }

    public function results(Request $request, string $id)
    {
        $v = $request->validate(['search' => ['nullable', 'string', 'max:100'], 'status' => ['nullable', 'in:Processed,Posted'],
            'page' => ['nullable', 'integer', 'between:1,100000'], 'limit' => ['nullable', 'integer', 'between:1,500'],
            // 1 = only the counts and the results with a take-home pay of zero or less (Payroll Closing Checklist), not every row
            'summary' => ['nullable', 'in:1'],
            // 1 = each row also has its slip items (List tab of the Monthly Salary Editor: one page of employees with their items)
            'slips' => ['nullable', 'in:1']]);
        $run = $this->payroll->get((int) $id);
        $this->may($request, $run->type);
        $q = $this->visible($request, $run)->when($v['status'] ?? null, fn ($q, $x) => $q->where('payroll_results.status', $x));
        if (isset($v['summary'])) {
            return $this->ok($this->summary($run, $q));
        }
        if (($v['search'] ?? '') !== '') {
            $like = '%'.addcslashes($v['search'], '%_\\').'%';
            $q->where(fn ($w) => $w->where('e.employee_no', 'like', $like)->orWhere('e.full_name', 'like', $like));
        }
        $limit = (int) ($v['limit'] ?? 50);
        $total = (clone $q)->count('payroll_results.id');
        $rows = $q->orderBy('e.full_name')->orderBy('payroll_results.id')->offset(((int) ($v['page'] ?? 1) - 1) * $limit)->limit($limit)
            ->get(['payroll_results.*', 'e.employee_no', 'e.full_name', 'e.join_date as e_join', 'e.resign_date as e_resign', 'e.department_code as e_department', 'e.job_title_code as e_title', 'e.job_level_code as e_level', 'e.physical_location_code as e_location']);

        $pays = [];
        $main = $this->payroll->mainPart();
        foreach ($this->db()->table('payroll_payments')->whereIn('result_id', $rows->pluck('id'))->where('status', '<>', 'Canceled')->orderBy('id')->get(['result_id', 'part', 'status']) as $p) {
            $pays[$p->result_id][$p->part === 'All' ? $main : (WageType::code($p->part) ?? $p->part)] = $p->status === 'Prepared' ? 'Transferred' : $p->status;
        }
        return $this->ok(['run' => $this->withParts($run, (array) $this->db()->table('payroll_runs')->where('id', $run->id)->first($this->columns())), 'total' => $total,
            'rows' => $rows->map(fn ($r) => $this->row($run, $r) + ['payment' => $pays[$r->id] ?? (object) []] + (isset($v['slips'])
                ? ['slip' => array_map(fn ($x) => ['item' => $x[0], 'kind' => $x[1], 'amount' => $x[2]], PayrollService::slip($run->type, $this->payroll->totals($r)))] : []))]);
    }

    public function show(Request $request, string $id, string $result)
    {
        $run = $this->payroll->get((int) $id);
        $this->may($request, $run->type);
        $r = $this->visible($request, $run)->where('payroll_results.id', (int) $result)->first(['payroll_results.*', 'e.employee_no', 'e.full_name'])
            ?? throw new HrisStop(404, 'NOT_FOUND', 'This result is not found.');
        $totals = $this->payroll->totals($r);

        // a payment after leaving (Monthly Salary Terminated Employee): the editor offers only the items of the salary template of the resign month
        $only = ! empty($totals['final']['refinal']) && $r->resign_date ? \App\Services\Hris\Payroll\TerminatedPay::items((int) $r->employee_id, (string) $r->resign_date) : null;

        return $this->ok($this->row($run, $r) + ['template_items' => $only, 'totals' => array_diff_key($totals, ['row' => 1]),
            'slip' => array_map(fn ($x) => ['item' => $x[0], 'kind' => $x[1], 'amount' => $x[2]], PayrollService::slip($run->type, $totals))]);
    }

    public function generate(Request $request)
    {
        // scheduled PCNs whose effective date has come are applied first (the user, 12-12-2026)
        app(\App\Services\Hris\Transactions\PcnDue::class)->apply();
        $v = $request->validate([
            'type' => ['required', 'in:Salary,THR'],
            'code' => ['required_if:type,THR', 'nullable', 'string', 'max:50'],
            'period' => ['required', 'regex:/^(19|20)\d{2}-(0[1-9]|1[0-2])$/'],
            'companies' => ['required', 'array', 'min:1', 'max:200'],
            'companies.*' => ['string', 'max:50'],
            'employees' => ['nullable', 'array', 'min:1', 'max:10000'],
            'employees.*' => ['string', 'max:30'],
            'after' => ['nullable', 'integer', 'min:0'],
            'limit' => ['nullable', 'integer', 'between:1,1000'],
            'cutoff' => ['nullable', 'date_format:Y-m-d'],
            'service_by' => ['nullable', 'in:Month,Date'],
            'prop_days' => ['nullable', 'integer', 'between:1,400'],
            'pph' => ['nullable', 'boolean'],
            // THR Process Entry as Blue (the user, 06-12-2026): Payment Cash or Monthly, the percentage of a first payment, THR Lalu, the loan
            'payment' => ['nullable', 'in:Cash,Monthly'],
            'pay_pct' => ['nullable', 'integer', 'between:1,100'],
            'thr_lalu' => ['nullable', 'boolean'],
            'loan_by' => ['nullable', 'in:Schedule,Percent'],
            'loan_pct' => ['nullable', 'integer', 'between:1,100'],
            'loan_seq' => ['nullable', 'in:Same,Next'],
        ]);
        $this->may($request, $v['type'], 'Add');
        $me = $this->user($request);
        $code = $v['type'] === 'THR' ? $v['code'] : '';

        return $this->ok($this->fresh(function () use ($v, $me, $code) {
            [$run, $n, $next] = $this->payroll->generate($me, $v['type'], $code, $v['period'], $v['companies'], $v['employees'] ?? null, (int) ($v['after'] ?? 0), $v['limit'] ?? null, $v['cutoff'] ?? null,
                $v['type'] === 'THR' && isset($v['service_by']) ? ['by' => $v['service_by'], 'days' => (int) ($v['prop_days'] ?? 365), 'pph' => (bool) ($v['pph'] ?? true),
                    'pay' => $v['payment'] ?? 'Cash', 'pct' => (int) ($v['pay_pct'] ?? 100), 'lalu' => (bool) ($v['thr_lalu'] ?? false),
                    'loan' => isset($v['loan_by']) ? ['by' => $v['loan_by'], 'pct' => (int) ($v['loan_pct'] ?? 100), 'seq' => $v['loan_seq'] ?? 'Same'] : []] : []);
            $this->log($me, 'Generate', $run, "$n employee(s)".($next === null ? '' : ' (part)'));

            // next: give it as after for the next part; null when everyone is done
            return ['id' => $run->id, 'version' => $run->version, 'status' => $run->status, 'employees' => $n, 'next' => $next, 'errors' => $this->payroll->errors];
        }));
    }

    public function action(Request $request, string $id, string $action)
    {
        $dated = in_array($action, ['transfer', 'pay'], true);
        $v = $request->validate([
            'version' => ['required', 'integer', 'min:1'],
            'employees' => ['nullable', 'array', 'min:1', 'max:'.($part = (int) config('hris.payroll_part'))],
            'employees.*' => ['integer', 'min:1'],
            'date' => [$dated ? 'required' : 'nullable', 'date_format:Y-m-d'],
            'part' => ['nullable', 'string', 'max:50'],
        ]);
        $run = $this->payroll->get((int) $id);
        $this->may($request, $run->type, self::ACTIONS[$action]);
        $me = $this->user($request);
        // Post, Unpost and Ungenerate calculate or change every employee in one request: a large payroll goes in parts, as the
        // screen sends it, so one request stays far below the time limit (load test 03-12-2026)
        if (! $dated && ! str_starts_with($action, 'cancel') && ! isset($v['employees'])
            && $this->db()->table('payroll_results')->where('run_id', $run->id)->whereIn('status', ['Processed', 'Posted'])->count() > $part) {
            throw new HrisStop(422, 'IN_PARTS', 'This payroll has more than '.number_format($part).' employees: send them in parts of at most '.number_format($part).'.');
        }

        return $this->ok($this->fresh(function () use ($run, $action, $v, $me) {
            $run->version = (int) $v['version'];
            $who = $v['employees'] ?? null;
            $part = $v['part'] ?? null;
            $n = match ($action) {
                'post' => $this->payroll->post($me, $run, $who),
                'unpost' => $this->payroll->unpost($me, $run, $who),
                'ungenerate' => $this->payroll->ungenerate($me, $run, $who),
                'recalculate' => $this->payroll->recalculate($me, $run, $who ?? throw new HrisStop(422, 'EMPLOYEES', 'Choose the employees.')),
                'transfer' => $this->payroll->transfer($me, $run, $v['date'], $part, $who),
                'cancel-transfer' => $this->payroll->cancelTransfer($me, $run, $part, $who),
                'pay' => $this->payroll->pay($me, $run, $v['date'], $part, $who),
                'cancel-payment' => $this->payroll->cancelPayment($me, $run, $part, $who),
            };
            $after = $this->payroll->get($run->id);
            $this->log($me, ucwords($action, '-'), $after, "$n employee(s)".(in_array($action, ['transfer', 'cancel-transfer', 'pay', 'cancel-payment'], true) && $run->type !== 'THR' ? ', '.$this->payroll->part($run, $part) : ''));

            return ['id' => $after->id, 'version' => $after->version, 'status' => $after->status, 'employees' => $n];
        }));
    }

    /** The bank file after the payment, with the accounts that were used. It is written in the audit. */
    public function bankFile(Request $request, string $id)
    {
        $run = $this->payroll->get((int) $id);
        $this->may($request, $run->type, 'Export');
        $me = $this->user($request);

        $part = $this->payroll->part($run, $request->query('part'));

        return $this->ok($this->fresh(function () use ($request, $run, $me, $part) {
            if (! $this->payroll->partPaid($run, $part)) {
                throw new HrisStop(409, 'STATUS', 'Confirm the payment first. The bank file is made after the payment.');
            }
            // the accounts that were used, the account type, the salary decision in force and who confirmed the payment (BankFile)
            $file = app(\App\Services\Hris\Payroll\BankFile::class);
            $rows = $file->details($run, $file->query($run, $part, $this->scope->employees($this->user($request))->select('employees.id'))
                ->when($request->query('employees'), fn ($q, $x) => $q->whereIn('r.employee_id', array_map('intval', array_slice(explode(',', (string) $x), 0, 1000))))->get(\App\Services\Hris\Payroll\BankFile::columns()));
            $this->log($me, 'Export', $run, 'Bank file'.($part === 'All' ? '' : ' '.$part).', '.count($rows).' row(s)');

            return $rows;
        }));
    }

    public function finalCases(Request $request)
    {
        $this->allow($request, self::FINAL, $this->schema->menus(self::FINAL)['open']);

        return $this->ok($this->final->cases($this->user($request)));
    }

    public function finalResults(Request $request)
    {
        $this->allow($request, self::FINAL, $this->schema->menus(self::FINAL)['open']);

        return $this->ok($this->final->query($this->user($request))->where('r.status', 'Posted')->orderByDesc('p.period')->orderBy('e.employee_no')
            ->get(['r.*', 'p.period', 'e.employee_no', 'e.full_name'])->pipe(function ($rows) {
                // A4-05: the job attributes, PPh template and PPh Start Date of each result
                $more = $this->final->attributes($rows);

                return $rows->map(fn ($r) => $this->finalView($r) + ($more[$r->id] ?? []));
            }));
    }

    public function finalProcess(Request $request)
    {
        $v = $request->validate(['terminations' => ['required', 'array', 'min:1', 'max:500'], 'terminations.*' => ['integer', 'min:1']]);
        $this->allow($request, self::FINAL, $this->schema->menus(self::FINAL)['edit'], 'Post');
        $me = $this->user($request);

        return $this->ok($this->fresh(function () use ($v, $me) {
            $done = $this->final->process($me, $v['terminations']);
            foreach ($done as $d) {
                $this->audit->add(['action' => 'Post', 'route' => self::FINAL, 'record' => $d['period'].' '.$d['employee_no'], 'detail' => 'PPh21 Final'], $me);
            }

            return $done;
        }));
    }

    public function finalCancel(Request $request, string $result)
    {
        $v = $request->validate(['version' => ['required', 'integer', 'min:1']]);
        $this->allow($request, self::FINAL, $this->schema->menus(self::FINAL)['edit'], 'Unpost');
        $me = $this->user($request);

        return $this->ok($this->fresh(function () use ($result, $v, $me) {
            $r = $this->final->cancel($me, (int) $result, (int) $v['version']);
            $this->audit->add(['action' => 'Unpost', 'route' => self::FINAL, 'record' => $r->period.' '.$r->employee_no, 'detail' => 'PPh21 Final canceled'], $me);

            return ['id' => $r->id];
        }));
    }

    private function finalView(object $r): array
    {
        return ['id' => $r->id, 'version' => $r->version, 'period' => $r->period, 'employee_no' => $r->employee_no, 'full_name' => $r->full_name, 'company_code' => $r->company_code,
            'posted_at' => $r->posted_at, 'outdated' => $this->final->outdated($r)] + array_diff_key($this->payroll->totals($r), ['source' => 1]);
    }

    private function may(Request $request, string $type, ?string $button = null): void
    {
        $this->allow($request, self::MENU[$type], $this->schema->menus(self::MENU[$type])[$button === null ? 'open' : 'edit'], $button);
    }

    /**
     * Display PPh-21 Annual: per employee the salary months of a year, the gross for tax (bruto) and the PPh 21 withheld, the
     * last month and whether it was final. Added up here, so the browser does not read every result of the year.
     */
    public function taxYear(Request $request)
    {
        $v = $request->validate(['year' => ['required', 'regex:/^(19|20)\d{2}$/']]);
        $this->may($request, 'Salary');
        // a payment of Monthly Salary Terminated Employee counts in the year it corrects (its resign year), also when paid in January /
        // February of the next year; it is not a month of its own (the user, 17-12-2026: the totals match PPh21 Final and the A1)
        $until = ((int) $v['year'] + 1).'-'.sprintf('%02d', \App\Services\Hris\Payroll\TerminatedPay::MONTHS);
        $runs = $this->db()->table('payroll_runs')->where('type', 'Salary')->whereBetween('period', [$v['year'].'-01', $until])->orderBy('period')->orderBy('code')->get();
        $m = [];
        foreach ($runs as $run) {
            // read by id in parts of 2,000 (an offset read every part again: 9 s for a year of 3,000 employees, U-05 18-12-2026), the same order
            $this->visible($request, $run)->select(['payroll_results.id', 'payroll_results.employee_id', 'payroll_results.company_code', 'payroll_results.totals_encrypted', 'e.employee_no', 'e.full_name'])
                ->chunkById(2000, function ($rows) use ($run, &$m, $v) {
                foreach ($rows as $r) {
                    $t = $this->payroll->totals($r);
                    $corr = ! empty($t['final']['refinal']);
                    if (! str_starts_with($corr ? (string) ($t['final']['to'] ?? $run->period) : $run->period, $v['year'])) {
                        continue;
                    }
                    $x = $m[$r->employee_no] ??= ['no' => $r->employee_no, 'name' => $r->full_name, 'co' => '', 'm' => 0, 'b' => 0.0, 'p' => 0.0, 'last' => '', 'fin' => false, 'corr' => []];
                    if ($corr) {
                        $x['b'] += (float) ($t['bruto'] ?? 0);
                        $x['p'] += (float) ($t['pph'] ?? 0);
                        $x['fin'] = true;
                        $x['corr'][] = $run->period;
                        $m[$r->employee_no] = $x;

                        continue;
                    }
                    $x['m']++;
                    $x['b'] += (float) ($t['bruto'] ?? 0);
                    $x['p'] += (float) ($t['pph'] ?? 0);
                    $x['last'] = $run->period;
                    $x['fin'] = ! empty($t['final']);
                    $x['co'] = $r->company_code ?: $x['co'];
                    $m[$r->employee_no] = $x;
                }
            }, 'payroll_results.id', 'id');
        }
        $this->taxYearMore($request, (string) $v['year'], $m);
        ksort($m, SORT_STRING);

        return $this->ok(array_values($m));
    }

    /**
     * Display PPh-21 Annual (A4-04 / A4-10, the user 17-12-2026): an employee with only an Approved PPh-21 Income Master in the year
     * is listed too (its months come from pph/detail), and a posted PPh21 Final makes the year final.
     */
    private function taxYearMore(Request $request, string $year, array &$m): void
    {
        $scope = $this->scope->employees($this->user($request))->select('employees.id');
        $income = $this->db()->table('module_records as r')->join('employees as e', 'e.id', '=', 'r.employee_id')->where('r.collection', \App\Services\Hris\Payroll\IncomeMaster::COLLECTION)
            ->where('r.status', 'Approved')->where('r.record_date', $year.'-01-01')->whereIn('r.employee_id', $scope)->get(['e.employee_no', 'e.full_name', 'e.company_code']);
        foreach ($income as $e) {
            $m[$e->employee_no] ??= ['no' => $e->employee_no, 'name' => $e->full_name, 'co' => (string) $e->company_code, 'm' => 0, 'b' => 0.0, 'p' => 0.0, 'last' => '', 'fin' => false, 'corr' => []];
        }
        $final = $this->db()->table('payroll_results as r')->join('payroll_runs as p', 'p.id', '=', 'r.run_id')->join('employees as e', 'e.id', '=', 'r.employee_id')->where('p.type', 'Final Tax')
            ->where('r.status', 'Posted')->where('p.period', 'like', $year.'-%')->whereIn('r.employee_id', $scope)->pluck('e.employee_no');
        foreach ($final as $no) {
            if (isset($m[$no])) {
                $m[$no]['fin'] = true;
            }
        }
    }

    /** The counts of a run and the results with a net of zero or less, read in parts so a large run needs little memory. */
    private function summary(object $run, $q): array
    {
        $out = ['total' => 0, 'posted' => 0, 'nonpositive' => []];
        $q->select(['payroll_results.*', 'e.employee_no', 'e.full_name'])->orderBy('payroll_results.id')->chunk(500, function ($rows) use ($run, &$out) {
            foreach ($rows as $r) {
                $out['total']++;
                $out['posted'] += $r->status === 'Posted' ? 1 : 0;
                $row = $this->row($run, $r);
                if ((float) $row['net'] <= 0) {
                    $out['nonpositive'][] = ['employee_no' => $row['employee_no'], 'full_name' => $row['full_name'], 'net' => $row['net'], 'status' => $row['status']];
                }
            }
        });

        return $out;
    }

    /**
     * Monthly Salary Terminated Employee (the user, 12-12-2026): the employees with a posted termination (Regular Termination) in
     * the year of the month, also when the termination date has not come yet (the user, 15-12-2026), searched and paged on the
     * server like Monthly Salary Editor: tab open = not processed for the month, res = processed. Only who left before the month
     * can be processed (payable); a later end date is paid in the Monthly Salary of the month. Process puts them in the Monthly
     * Salary of that month; the payment is taxed by taxing the year again (Engine::afterLeaving) and edited in Monthly Salary Editor.
     */
    public function terminatedList(Request $request)
    {
        $v = $request->validate(['period' => ['required', 'date_format:Y-m'], 'search' => ['nullable', 'string', 'max:100'], 'tab' => ['nullable', 'in:open,res'],
            'resign_month' => ['nullable', 'date_format:Y-m'], 'page' => ['nullable', 'integer', 'between:1,100000'], 'limit' => ['nullable', 'integer', 'between:1,500']]);
        $this->allow($request, self::TERMINATED, $this->schema->menus(self::TERMINATED)['open']);
        $p = $v['period'];
        // only the 2 months after the resign month (findings A2-29, 16-12-2026): resign August -> September and October
        [$from, $to] = \App\Services\Hris\Payroll\TerminatedPay::window($p);
        if (($v['resign_month'] ?? '') !== '') {
            if (! in_array($v['resign_month'], \App\Services\Hris\Payroll\TerminatedPay::resignMonths($p), true)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['resign_month' => 'Choose one of the 2 months before '.$p.'.']);
            }
            [$from, $to] = [$v['resign_month'].'-01', date('Y-m-t', strtotime($v['resign_month'].'-01'))];
        }
        $run = $this->db()->table('payroll_runs')->where('type', 'Salary')->where('period', $p)->first();
        $marks = $this->db()->table('transactions')->where('type', self::TERMINATED)->where('status', 'Posted')->where('period', $p)->pluck('employee_id')->all();
        $base = $this->scope->employees($this->user($request))->whereNotNull('employees.resign_date')->whereBetween('employees.resign_date', [$from, $to])
            ->whereColumn('employees.resign_date', '>=', 'employees.join_date')
            ->whereExists(fn ($q) => $q->from('transactions as tt')->whereColumn('tt.employee_id', 'employees.id')->where('tt.type', '/employee_termination')
                ->where('tt.status', 'Posted'));
        $res = (clone $base)->whereIn('employees.id', $marks ?: [0])->count('employees.id');
        $open = (clone $base)->count('employees.id') - $res;
        $q = (clone $base)->when(($v['tab'] ?? 'open') === 'res', fn ($q) => $q->whereIn('employees.id', $marks ?: [0]), fn ($q) => $q->whereNotIn('employees.id', $marks ?: [0]));
        if (($v['search'] ?? '') !== '') {
            $like = '%'.addcslashes($v['search'], '%_\\').'%';
            $q->where(fn ($w) => $w->where('employees.employee_no', 'like', $like)->orWhere('employees.full_name', 'like', $like));
        }
        $limit = (int) ($v['limit'] ?? 25);
        $total = (clone $q)->count('employees.id');
        $rows = $q->orderBy('employees.employee_no')->offset(((int) ($v['page'] ?? 1) - 1) * $limit)->limit($limit)->get(['employees.id', 'employees.employee_no', 'employees.full_name',
            'employees.company_code', 'employees.join_date', 'employees.resign_date', 'employees.job_title_code', 'employees.department_code']);
        $results = $run && $rows->isNotEmpty() ? $this->payroll->results($run)->whereIn('employee_id', $rows->pluck('id'))->pluck('status', 'employee_id') : collect();
        $marks = array_flip($marks);
        $resign = $rows->mapWithKeys(fn ($e) => [(int) $e->id => (string) $e->resign_date])->all();
        $templates = \App\Services\Hris\Payroll\TerminatedPay::templates($resign);
        $decisions = \App\Services\Hris\Payroll\TerminatedPay::decisions($resign);

        return $this->ok(['period' => $p, 'resign_months' => \App\Services\Hris\Payroll\TerminatedPay::resignMonths($p), 'run' => $run ? ['id' => $run->id, 'status' => $run->status, 'version' => $run->version] : null,
            'counts' => ['open' => $open, 'res' => $res], 'total' => $total, 'rows' => $rows->map(fn ($e) => ['employee_no' => $e->employee_no, 'full_name' => $e->full_name,
                'company_code' => $e->company_code, 'join_date' => $e->join_date, 'resign_date' => $e->resign_date, 'job_title_code' => $e->job_title_code, 'department_code' => $e->department_code,
                'template' => $templates[$e->id]['code'] ?? null, 'decision_no' => $decisions[$e->id]['number'] ?? null, 'decision_date' => $decisions[$e->id]['effective_date'] ?? null,
                'payable' => ($why = \App\Services\Hris\Payroll\TerminatedPay::refusal((string) $e->resign_date, $p)) === null, 'why' => $why, 'processed' => isset($marks[$e->id]), 'status' => $results[$e->id] ?? null])->values()->all()]);
    }

    /**
     * The tax correction of Monthly Salary Terminated Employee (findings A2-30, 16-12-2026): per payment after the resign month of the
     * year, the yearly tax before and after it (as the PPh21 Final report), the month it was processed in and the month whose SPT
     * Masa and 1721-A1 must be corrected (Pembetulan: the resign month, the end of the tax period).
     */
    public function terminatedTax(Request $request)
    {
        // by = processed: the payments processed in the year (Monthly Salary Terminated Employee); by = correction: the payments that
        // correct the year, also those paid in January / February of the next year (PPh21 Final and e-Bupot A1; the user, O-23 17-12-2026)
        $v = $request->validate(['year' => ['required', 'regex:/^(19|20)\d\d$/'], 'by' => ['nullable', 'in:processed,correction']]);
        $this->allow($request, self::TERMINATED, array_merge($this->schema->menus(self::TERMINATED)['open'], $this->schema->menus(self::FINAL)['open']));
        $byCorrection = ($v['by'] ?? 'processed') === 'correction';
        $out = [];
        $runs = $this->db()->table('payroll_runs')->where('type', 'Salary')->whereBetween('period', [$v['year'].'-01', $byCorrection ? ((int) $v['year'] + 1).'-'.sprintf('%02d', \App\Services\Hris\Payroll\TerminatedPay::MONTHS) : $v['year'].'-12'])
            ->orderBy('period')->get();
        foreach ($runs as $run) {
            $marks = $this->db()->table('transactions')->where('type', self::TERMINATED)->where('status', 'Posted')->where('period', $run->period)->pluck('employee_id')->all();
            if (! $marks) {
                continue;
            }
            $rows = $this->payroll->results($run)->join('employees as e', 'e.id', '=', 'payroll_results.employee_id')->whereIn('payroll_results.employee_id', $marks)
                ->whereIn('e.id', $this->scope->employees($this->user($request))->select('employees.id'))
                ->orderBy('e.employee_no')->get(['payroll_results.*', 'e.employee_no', 'e.full_name', 'e.resign_date as e_resign', 'e.company_code as e_company']);
            foreach ($rows as $r) {
                $c = \App\Services\Hris\Payroll\TerminatedPay::correction($this->payroll->totals($r));
                if ($c === null || ($byCorrection && ! str_starts_with((string) $c['to'], $v['year']))) {
                    continue;
                }
                $out[] = ['employee_no' => $r->employee_no, 'full_name' => $r->full_name, 'company_code' => $r->company_code ?: $r->e_company, 'resign_date' => $r->e_resign,
                    'processed_period' => $run->period, 'correction_period' => $c['to'], 'm1' => $c['from'], 'ptkp' => $r->tax_status_code, 'status' => $r->status] + $c;
            }
        }

        return $this->ok(['year' => $v['year'], 'rows' => $out]);
    }

    /** Process (put in the payroll of the month) or cancel chosen employees who left; the others are reported as not processed. */
    public function terminatedProcess(Request $request, string $action)
    {
        $v = $request->validate(['period' => ['required', 'date_format:Y-m'], 'employees' => ['required', 'array', 'min:1', 'max:1000'], 'employees.*' => ['string', 'max:30']]);
        $this->allow($request, self::TERMINATED, $this->schema->menus(self::TERMINATED)['edit'], $action === 'process' ? 'Add' : 'Delete');
        // ungenerate: the result goes, the employee stays processed for the month, so his rights can be added in Other Income
        // (a processed result locks Other Income; the user, 12-12-2026: ungenerate first) and Process calculates him again
        $me = $this->user($request);
        $p = $v['period'];

        return $this->ok($this->fresh(function () use ($v, $me, $p, $action) {
            $errors = [];
            $go = [];
            $out = [];
            $run = $this->db()->table('payroll_runs')->where('type', 'Salary')->where('period', $p)->first();
            $people = $this->scope->employees($me)->whereIn('employees.employee_no', $v['employees'])->lockForUpdate()->get()->keyBy('employee_no');
            foreach (array_unique($v['employees']) as $no) {
                $e = $people[$no] ?? null;
                $posted = $e && $run && $this->payroll->results($run)->where('employee_id', $e->id)->where('status', 'Posted')->exists();
                $why = match (true) {
                    ! $e => 'Not found or not in your data scope.',
                    // cancel / ungenerate stay possible; process only in the 2 months after the resign month, in the same tax year
                    $action === 'process' && ($no_ = \App\Services\Hris\Payroll\TerminatedPay::refusal($e->resign_date ? (string) $e->resign_date : null, $p)) !== null => $no_,
                    ! $e->resign_date || $e->resign_date >= $p.'-01' => 'Did not leave before '.$p.': this employee is in the Monthly Salary of the month.',
                    $posted => 'The salary of '.$p.' of this employee is posted. Unpost it first.',
                    default => null,
                };
                if ($why !== null) {
                    $errors[] = ['employee_no' => $no, 'message' => $why];

                    continue;
                }
                $mark = $this->db()->table('transactions')->where('type', self::TERMINATED)->where('employee_id', $e->id)->where('period', $p)->where('status', 'Posted')->first();
                $now = \App\Services\Hris\HrisTime::now();
                if ($action === 'process' && ! $mark) {
                    $this->db()->table('transactions')->insert(['type' => self::TERMINATED, 'employee_id' => $e->id, 'request_id' => (string) \Illuminate\Support\Str::uuid(),
                        'company_code' => $e->company_code, 'location_code' => $e->physical_location_code ?? null, 'department_code' => $e->department_code, 'job_level_code' => $e->job_level_code ?? null,
                        'transaction_date' => $p.'-01', 'period' => $p, 'description' => 'Monthly Salary Terminated Employee', 'status' => 'Posted', 'posted_at' => $now, 'posted_by' => $me->id,
                        'data' => json_encode(['periode' => $p]), 'created_at' => $now, 'created_by' => $me->id]);
                } elseif ($action === 'ungenerate') {
                    if (! $mark) {
                        $errors[] = ['employee_no' => $no, 'message' => 'Not processed for '.$p.'.'];

                        continue;
                    }
                    $out[] = (int) $e->id;

                    continue;
                } elseif ($action === 'cancel' && $mark) {
                    $this->db()->table('transactions')->where('id', $mark->id)->update(['status' => 'Canceled', 'updated_at' => $now, 'updated_by' => $me->id]);
                }
                $go[$e->company_code][] = $no;
            }
            $n = 0;
            if ($action === 'ungenerate') {
                $mine = $run && $out ? $this->payroll->results($run)->whereIn('employee_id', $out)->pluck('employee_id')->all() : [];
                if ($mine) {
                    $n = $this->payroll->ungenerate($me, $run, $mine);
                    $this->log($me, 'Terminated Employee Ungenerate', $run, $n.' employee(s)');
                }

                return ['employees' => $n, 'errors' => $errors];
            }
            foreach ($go as $company => $numbers) {
                [$r, $done] = $this->payroll->generate($me, 'Salary', '', $p, [(string) $company], $numbers);
                $n += $done;
                $errors = array_merge($errors, $this->payroll->errors);
                $this->payroll->errors = [];
                $this->log($me, $action === 'process' ? 'Terminated Employee' : 'Terminated Employee Cancel', $r, count($numbers).' employee(s)');
            }

            return ['employees' => $n, 'errors' => $errors];
        }));
    }

    private function visible(Request $request, object $run)
    {
        return $this->payroll->results($run)->join('employees as e', 'e.id', '=', 'payroll_results.employee_id')
            ->whereIn('e.id', $this->scope->employees($this->user($request))->select('employees.id'));
    }

    /**
     * The payment parts of a Salary run per wage type (code, name, main, transfer and payment date; the user 16-12-2026). nu_transfer_date and
     * nu_payment_date stay for old screens: the dates of the first part after the main type.
     */
    private function withParts(object $run, array $row): array
    {
        if ($run->type !== 'Salary') {
            return $row;
        }
        $parts = $this->payroll->partInfo($run);
        $next = $parts[1] ?? null;

        return ['parts' => $parts, 'nu_transfer_date' => $next['transfer_date'] ?? null, 'nu_payment_date' => $next['payment_date'] ?? null] + $row;
    }

    /** @return string[] */
    private function columns(): array
    {
        return ['id', 'type', 'code', 'period', 'status', 'cutoff_date', 'transfer_date', 'payment_date', 'nu_transfer_date', 'nu_payment_date', 'engine_version', 'is_historical', 'version'];
    }

    private function row(object $run, object $r): array
    {
        $t = $this->payroll->totals($r);
        $thr = $run->type === 'THR';
        // the job of the result; a result of before HRIS has none, then the job of the employee (user, 03-12-2026). A result made
        // by HRIS keeps what it recorded when processed: a termination posted later does not give it a termination date
        // (findings 11-12-2026)
        $old = fn (string $col, string $now) => ($r->$col ?? null) ?: ($run->is_historical ? ($r->$now ?? null) : null);

        return ['id' => $r->id, 'employee_id' => $r->employee_id, 'employee_no' => $r->employee_no, 'full_name' => $r->full_name, 'status' => $r->status, 'revision' => $r->revision,
            'company_code' => $r->company_code, 'department_code' => $old('department_code', 'e_department'),
            'join_date' => $old('join_date', 'e_join'), 'resign_date' => $old('resign_date', 'e_resign'), 'job_title_code' => $old('job_title_code', 'e_title'), 'job_level_code' => $old('job_level_code', 'e_level'),
            'location_code' => $old('physical_location_code', 'e_location'), 'payroll_location_code' => $r->payroll_location_code, 'employee_type_code' => $r->employee_type_code, 'gross' => $thr ? $t['total'] : $t['gross'], 'tax' => ($t['dt'] ?? false) ? '0' : $t['pph'],
            'net' => $thr ? Q::text(Q::sub($t['total'], $t['pph'])) : $t['thp']];
    }

    private function log(object $me, string $action, object $run, string $detail): void
    {
        $this->audit->add(['action' => $action, 'route' => self::MENU[$run->type], 'record' => trim($run->type.' '.$run->code).' '.$run->period, 'detail' => $detail], $me);
    }
}
