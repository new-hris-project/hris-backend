<?php

namespace App\Services\Hris\Payroll;

use App\Http\Controllers\Hris\HrisStop;
use App\Services\Hris\EmployeeScope;
use App\Services\Hris\HrisTime;
use Illuminate\Support\Facades\DB;

/**
 * PPh21 Final: a termination that was posted after the payroll of its month, and a move to another company that the payroll
 * of the last month at the old company did not know yet (its next month was paid at the new company; a move ends the tax
 * period at the old company like a resignation, the user 08-12-2026 and 12-12-2026). The tax is calculated again as the last
 * month, from income that was really paid. Payroll, payments and THR never change; the result has the figures of that
 * month before and after.
 */
class FinalTaxService
{
    public function __construct(private PayrollData $data, private PayrollService $payroll, private EmployeeScope $scope)
    {
    }

    /** @return array<int, array<string, mixed>> every case, with "why" when it cannot be processed */
    public function cases(object $user, ?array $terminations = null): array
    {
        $terms = $this->db()->table('transactions as t')->join('employees as e', 'e.id', '=', 't.employee_id')->where('t.type', '/employee_termination')->where('t.status', 'Posted')
            ->whereNotNull('e.resign_date')->whereColumn('e.resign_date', 't.effective_date')->whereIn('e.id', $this->scope->employees($user)->select('employees.id'))
            ->when($terminations !== null, fn ($q) => $q->whereIn('t.id', $terminations))->orderBy('e.id')
            ->get(['t.id', 't.employee_id', 't.effective_date', 't.reason_code', 'e.employee_no', 'e.full_name', 'e.join_date']);
        $rows = $this->paid($terms->pluck('employee_id')->unique()->all());
        $done = $this->db()->table('payroll_results as r')->join('payroll_runs as p', 'p.id', '=', 'r.run_id')->where('p.type', 'Final Tax')->where('r.status', 'Posted')->pluck('r.source_transaction_id')->flip();
        $runs = $this->db()->table('payroll_runs')->where('type', 'Salary')->get(['period', 'is_historical'])->keyBy('period');
        $out = [];
        foreach ($terms as $t) {
            $year = substr($t->effective_date, 0, 4);
            $month = substr($t->effective_date, 0, 7);
            $mine = $rows[$t->employee_id] ?? [];
            $paid = array_values(array_filter($mine, fn ($r) => $r->type === 'Salary' && $r->status === 'Posted' && $r->period >= $month && substr($r->period, 0, 4) === $year));
            if (isset($done[$t->id]) || ($paid && ! array_filter($paid, fn ($r) => ! $r->is_historical)) || (! $paid && isset($runs[$month]) && $runs[$month]->is_historical)) {
                continue;
            }
            $case = ['id' => $t->id, 'employee_id' => $t->employee_id, 'employee_no' => $t->employee_no, 'full_name' => $t->full_name, 'resign_date' => $t->effective_date, 'join_date' => $t->join_date, 'period' => $month, 'reason' => 'Resign', 'company' => null, 'why' => null];
            if (! $paid) {
                $waiting = array_filter($mine, fn ($r) => $r->type === 'Salary' && $r->period === $month);
                $case['why'] = match (true) {
                    ! isset($runs[$month]) => "Payroll $month is not generated yet. When it is generated after this termination, it is calculated as final.",
                    (bool) $waiting => "The salary of $month is not posted yet. Post it first.",
                    default => "There is no salary in payroll $month. Process this employee after the remaining salary is paid and posted.",
                };
            } else {
                $last = end($paid);
                $case['period'] = $last->period;
                // any posted salary month of the year from the termination month on that has the final tax (UAT 14-12-2026):
                // a final in a later month (for example the last salary month after the resign month) is final in payroll too
                $final = array_values(array_filter($paid, fn ($r) => isset($this->payroll->totals($r)['final'])));
                if ($final) {
                    $case['period'] = end($final)->period;
                    $case['why'] = 'Already calculated as final in payroll '.end($final)->period.'.';
                } elseif (count($paid) > 1) {
                    $case['why'] = 'Paid in more than one month from the termination month on ('.implode(', ', array_column($paid, 'period')).'). Check the salary first.';
                }
            }
            if ($case['why'] === null && ($late = $this->laterEnd((int) $t->employee_id, $case['period'], (string) $t->effective_date, $mine)) !== null) {
                [$case['why'], $case['period']] = $late;
            }
            $out[] = $case;
        }

        return [...$out, ...$this->transfers($user, $terminations, $done)];
    }

    /**
     * Moves to another company: two posted salary months of a year one after the other at different companies, the later one
     * made by this HRIS, and the earlier one not final. The case is the last month at the old company; its id is the posted PCN
     * to the new company.
     */
    private function transfers(object $user, ?array $ids, $done): array
    {
        $moved = $this->db()->table('payroll_results as r')->join('payroll_runs as p', 'p.id', '=', 'r.run_id')->where('p.type', 'Salary')->where('r.status', 'Posted')
            ->whereIn('r.employee_id', $this->scope->employees($user)->select('employees.id'))
            ->groupBy('r.employee_id', DB::raw('left(p.period, 4)'))->havingRaw('count(distinct r.company_code) > 1')->pluck('r.employee_id')->unique()->all();
        if (! $moved) {
            return [];
        }
        $people = $this->db()->table('employees')->whereIn('id', $moved)->get(['id', 'employee_no', 'full_name', 'join_date', 'resign_date'])->keyBy('id');
        $pcn = $this->db()->table('transactions')->whereIn('employee_id', $moved)->where('type', '/employee_movement')->where('status', 'Posted')->whereNotNull('company_code')
            ->orderBy('effective_date')->orderBy('id')->get(['id', 'employee_id', 'company_code', 'effective_date'])->groupBy('employee_id');
        $out = [];
        foreach ($this->paid($moved) as $id => $rows) {
            $salary = array_values(array_filter($rows, fn ($r) => $r->type === 'Salary' && $r->status === 'Posted'));
            foreach ($salary as $i => $a) {
                $b = $salary[$i + 1] ?? null;
                if (! $b || $b->is_historical || $b->company_code === $a->company_code || substr($a->period, 0, 4) !== substr($b->period, 0, 4)) {
                    continue;
                }
                // a resignation in that month is a termination case
                $e = $people[$id];
                if ($e->resign_date !== null && substr($e->resign_date, 0, 7) === $a->period) {
                    continue;
                }
                // the PCN to the new company: the first one of its year that is not before the last month at the old company
                $t = ($pcn[$id] ?? collect())->first(fn ($t) => $t->company_code === $b->company_code && substr($t->effective_date, 0, 4) === substr($b->period, 0, 4) && substr($t->effective_date, 0, 7) > $a->period);
                if (($t && isset($done[$t->id])) || ($ids !== null && (! $t || ! in_array($t->id, $ids)))) {
                    continue;
                }
                $case = ['id' => $t?->id, 'employee_id' => $id, 'employee_no' => $e->employee_no, 'full_name' => $e->full_name, 'resign_date' => date('Y-m-t', strtotime($a->period.'-01')),
                    'join_date' => $e->join_date, 'period' => $a->period, 'reason' => 'Transfer', 'company' => $a->company_code, 'to_company' => $b->company_code, 'why' => null];
                $case['why'] = match (true) {
                    isset($this->payroll->totals($a)['final']) => "Already calculated as final in payroll {$a->period}.",
                    ! $t => "There is no posted PCN that moves this employee to company {$b->company_code}.",
                    default => null,
                };
                $out[] = $case;
            }
        }

        return $out;
    }

    /**
     * A4-03 (the user, 17-12-2026): a PPh End Date (end of the PPh method in PPh-21 Employee Define) later in the year than the
     * month of the case moves the final month to the month of the PPh End Date, the last month with income (e.g. a THR paid
     * after leaving, finalized by the THR). The earlier month is not finalized here. @return array{0:string,1:string}|null why, month
     */
    private function laterEnd(int $employee, string $period, string $resign, array $mine): ?array
    {
        $end = (string) $this->db()->table('employee_assignments')->where('employee_id', $employee)->where('type', 'PPH_TEMPLATE')->where('is_active', true)->max('effective_to');
        $endMonth = substr($end, 0, 7);
        if ($end === '' || substr($end, 0, 10) <= substr($resign, 0, 10) || substr($end, 0, 4) !== substr($resign, 0, 4) || $endMonth <= $period) {
            return null;
        }
        $day = date('d M Y', strtotime($end));
        $later = array_values(array_filter($mine, fn ($r) => $r->status === 'Posted' && $r->period > $period && $r->period <= $endMonth));
        foreach (array_reverse($later) as $r) {
            $t = $this->payroll->totals($r);
            if (isset($t['final']) || isset($t['refinal'])) {
                return ['Already calculated as final in '.($r->type === 'THR' ? 'THR' : 'payroll')." {$r->period} (PPh End Date $day).", $r->period];
            }
        }
        if ($later) {
            $last = end($later);

            return ["The PPh End Date is $day: income was paid in {$last->period} after this month, so the final PPh 21 is made in {$last->period}, not in $period. Check that payment or the PPh End Date.", $last->period];
        }
        if (! $this->db()->table('payroll_runs')->where('type', 'Salary')->where('period', $endMonth)->whereIn('status', ['Posted', 'Transferred', 'Paid'])->exists()) {
            return ["The PPh End Date is $day: the final PPh 21 is made in $endMonth, the last month of the tax period (for example with a THR paid then). Process it after the payroll of $endMonth is posted, or change the PPh End Date.", $period];
        }

        return null;
    }

    /** @param int[] $terminations @return array<int, array{employee_no:string, period:string}> */
    public function process(object $user, array $terminations): array
    {
        $ids = $this->db()->table('transactions')->whereIn('id', $terminations)->whereNotNull('employee_id')->orderBy('employee_id')->pluck('employee_id')->unique()->all();
        $this->db()->table('employees')->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->pluck('id');
        $cases = $this->cases($user, $terminations);
        $bad = array_filter($cases, fn ($c) => $c['why'] !== null);
        if ($bad || count($cases) !== count(array_unique($terminations))) {
            throw new HrisStop(409, 'NOT_READY', $bad ? reset($bad)['employee_no'].': '.reset($bad)['why'] : 'One of these employees cannot be processed any more. Reload the list.');
        }
        $out = [];
        foreach ($cases as $c) {
            $r = $this->calculate($c);
            $run = ['type' => 'Final Tax', 'code' => '', 'period' => $c['period']];
            $this->db()->table('payroll_runs')->insertOrIgnore($run + ['status' => 'Posted', 'engine_version' => Engine::VERSION, 'created_at' => HrisTime::now(), 'created_by' => $user->id]);
            $runId = $this->db()->table('payroll_runs')->where($run)->lockForUpdate()->value('id');
            $e = ['company' => $c['company'] ?? null] + $this->data->employee($c['employee_id'], $c['period']);
            $e['company'] ??= $this->data->employee($c['employee_id'], $c['period'])['company'];
            $revision = (int) $this->db()->table('payroll_results')->where('run_id', $runId)->where('employee_id', $c['employee_id'])->max('revision') + 1;
            $this->db()->table('payroll_results')->insert(['run_id' => $runId, 'employee_id' => $c['employee_id'], 'revision' => $revision, 'status' => 'Posted', 'company_code' => $e['company'],
                'physical_location_code' => $e['location'], 'payroll_location_code' => $e['payroll_location'], 'department_code' => $e['department'], 'job_title_code' => $e['title'],
                'job_level_code' => $e['level'], 'employee_type_code' => $e['type'], 'cost_center_code' => $e['cost_center'], 'join_date' => $e['join'], 'resign_date' => $e['resign'],
                'tax_status_code' => $r['ptkp'], 'tax_category' => Tax::category($r['ptkp']), 'source_transaction_id' => $c['id'], 'totals_encrypted' => $this->payroll->sealTotals($c['employee_id'], $r),
                'posted_at' => HrisTime::now(), 'posted_by' => $user->id, 'created_at' => HrisTime::now(), 'created_by' => $user->id]);
            $out[] = ['employee_no' => $c['employee_no'], 'period' => $c['period']];
        }

        return $out;
    }

    /** Only the result is canceled. */
    public function cancel(object $user, int $result, int $version): object
    {
        $r = $this->find($user, $result);
        $this->db()->table('employees')->where('id', $r->employee_id)->lockForUpdate()->first(['id']);
        $n = $this->db()->table('payroll_results')->where('id', $r->id)->where('version', $version)->where('status', 'Posted')
            ->update(['status' => 'Replaced', 'version' => $version + 1, 'updated_at' => HrisTime::now(), 'updated_by' => $user->id]);
        if ($n !== 1) {
            throw new HrisStop(409, 'CHANGED', 'Someone else changed this result. Reload it and try again.');
        }

        return $r;
    }

    public function query(object $user)
    {
        return $this->db()->table('payroll_results as r')->join('payroll_runs as p', 'p.id', '=', 'r.run_id')->join('employees as e', 'e.id', '=', 'r.employee_id')
            ->where('p.type', 'Final Tax')->whereIn('r.employee_id', $this->scope->employees($user)->select('employees.id'));
    }

    public function find(object $user, int $id): object
    {
        return $this->query($user)->where('r.id', $id)->where('r.status', 'Posted')->first(['r.*', 'p.period', 'e.employee_no', 'e.full_name'])
            ?? throw new HrisStop(404, 'NOT_FOUND', 'This result is not found.');
    }

    /**
     * A4-05 (the user, 17-12-2026): per result the job attributes of the month (company, job title, job level, organization, payroll
     * location, work location, as the result keeps them), the PPh template of the month and the PPh Start Date (the first day of the
     * tax period; the start of the PPh template when it starts later in that month). @return array<int, array<string, string>>
     */
    public function attributes($rows): array
    {
        $names = [];
        $name = function (string $collection, ?string $code) use (&$names): string {
            if ($code === null || $code === '') {
                return '';
            }
            $names[$collection] ??= $this->db()->table('master_records')->where('collection', $collection)->where('status', '<>', 'Deleted')->pluck('name', 'record_key')->all();

            return (string) ($names[$collection][$code] ?? '');
        };
        $tpl = $this->db()->table('employee_assignments')->whereIn('employee_id', collect($rows)->pluck('employee_id')->unique()->all())->where('type', 'PPH_TEMPLATE')->where('is_active', true)
            ->orderBy('effective_from')->orderBy('id')->get(['employee_id', 'code', 'effective_from', 'effective_to'])->groupBy('employee_id');
        $out = [];
        foreach ($rows as $r) {
            $t = $this->payroll->totals($r);
            $year = substr((string) $r->period, 0, 4);
            $last = date('Y-m-t', strtotime($r->period.'-01'));
            $in = collect($tpl[$r->employee_id] ?? [])->filter(fn ($a) => (string) $a->effective_from <= $last)->last();
            $start = sprintf('%s-%02d-01', $year, (int) ($t['m1'] ?? 1));
            $own = substr((string) ($in->effective_from ?? ''), 0, 10);
            if ($own > $start && substr($own, 0, 7) === substr($start, 0, 7)) {
                $start = $own;
            }
            $code = (string) ($in->code ?? '');
            $out[$r->id] = ['pph_start' => $start, 'company_name' => $name('/perusahaan', $r->company_code), 'job_title_code' => (string) $r->job_title_code,
                'job_title_name' => $name('/posisi', $r->job_title_code), 'job_level_code' => (string) $r->job_level_code, 'job_level_name' => $name('/tingkat_jabatan', $r->job_level_code),
                'organization_code' => (string) $r->department_code, 'organization_name' => $name('/department', $r->department_code),
                'payroll_location_code' => (string) $r->payroll_location_code, 'payroll_location_name' => $name('/lokasi', $r->payroll_location_code),
                'work_location_code' => (string) $r->physical_location_code, 'work_location_name' => $name('/lokasi', $r->physical_location_code),
                'pph_template' => $code, 'pph_template_name' => $name('/pph_template', $code)];
        }

        return $out;
    }

    /** The paid figures a result was made from. When they change, the result must be made again. */
    public function outdated(object $result): bool
    {
        $t = $this->payroll->totals($result);
        $e = $this->db()->table('employees')->where('id', $result->employee_id)->first(['employment_status', 'resign_date']);

        // a termination in progress keeps the employee Active until the resign date; an unposted one takes the resign date away
        if (($t['reason'] ?? '') === 'Transfer') {
            return $this->source($this->months($result->employee_id, $t['resign'], $t['period'])) !== $t['source'];
        }

        return $e->resign_date === null || $e->resign_date !== $t['resign'] || $this->source($this->months($result->employee_id, $t['resign'], $t['period'])) !== $t['source'];
    }

    private function calculate(array $c): array
    {
        $this->data->load([$c['employee_id']], substr($c['period'], 0, 4));
        $year = (int) substr($c['period'], 0, 4);
        $months = $this->months($c['employee_id'], $c['resign_date'], $c['period']);
        $source = $this->source($months);
        // an imported join month paid again with the next imported month counts once (PayrollData::carriedJoin)
        foreach ($months as $k => $m) {
            if ($this->data->carriedJoin($c['employee_id'], $m['p'])) {
                $months[$k] = array_merge($m, ['b' => Q::n($m['thr']), 'C' => Q::n($m['gu'] ? 0 : $m['thr']), 'X' => Q::n(0), 'iur' => Q::n(0), 'iurC' => Q::n(0)]);
            }
        }
        $last = end($months);
        if (! $last || $last['p'] !== $c['period'] || $last['ptkp'] === null) {
            throw new HrisStop(409, 'NOT_READY', $c['employee_no'].': the last paid month is not found.');
        }
        // someone who joins after the cut-off day is paid one month later; a longer gap is an earlier company or system
        $joined = (int) substr($c['join_date'], 0, 4) === $year ? (int) substr($c['join_date'], 5, 2) : 1;
        // after a transfer to another company the tax year starts in the month of the transfer
        $joined = max($joined, $this->data->companyMonth($c['employee_id'], $c['period']) ?? 1);
        if ($c['reason'] === 'Transfer') {
            // the months paid at the old company, back from the last one (a migrated PCN has no old company: the slips say it)
            $k = (int) substr($c['period'], 5, 2);
            while ($k > 1 && ($this->resultCompany($c['employee_id'], sprintf('%d-%02d', $year, $k - 1)) ?? $c['company']) === $c['company']) {
                $k--;
            }
            $joined = max($joined, $k);
        }
        $firstPaid = min(array_map(fn ($m) => (int) substr($m['p'], 5), array_filter($months, fn ($m) => $m['ptkp'] !== null)));
        $gap = (int) substr($c['join_date'], 0, 4) < $year ? $firstPaid > 1 : $firstPaid - $joined > 1;
        $to = max($joined, (int) substr($c['resign_date'], 5, 2));
        $from = min($to, $gap ? $firstPaid : $joined);
        $paid = array_filter($months, fn ($m) => (int) substr($m['p'], 5) >= $from && (int) substr($m['p'], 5) <= $to);
        $count = $this->data->taxMonths(['join' => $c['join_date'], 'resign' => $c['resign_date']], $year, $from, $to, array_map(fn ($m) => Q::add($m['b'], $m['X']), $paid));
        $months = array_values(array_filter($months, fn ($m) => (int) substr($m['p'], 5) >= $joined));
        $sum = fn (string $k, array $rows) => Q::add(0, ...array_column($rows, $k));
        $earlier = array_slice($months, 0, -1);
        $status = $last['ptkp'];
        $reason = $c['reason'] === 'Transfer' ? 'Transfer' : (($this->data->termination($c['employee_id'], (string) $year)['death'] ?? false) ? 'Death' : 'Resign');
        $method = $this->data->taxMethod($c['employee_id'], $c['period']);
        $before = ['bruto' => Q::add($last['b'], $last['X']), 'pph' => $last['w'], 'tunj' => $last['X']];
        if (in_array($method, ['Gross Up', 'Mix'], true) || in_array(true, array_column($months, 'gu'), true)) {
            $y = $this->data->tax->grossUpYear($sum('b', $months), $sum('C', $months), $sum('iur', $months), $sum('iurC', $months), $count, $status, $reason, 0, 0, $sum('irr', $months), $this->data->mixYear($c['employee_id'], (string) $year, $from, $to));
            $x = Q::sub($y['X'], $sum('X', $earlier));
            $paid = $sum('w', $earlier);
            $after = ['bruto' => Q::add($last['b'], $x), 'pph' => Q::sub($y['tax'], $paid), 'tunj' => $x];
            $detail = ['bruto' => Q::add($sum('b', $months), $y['X']), 'tunjYear' => $y['X'], 'bj' => Q::round($y['F']['bj']), 'iur' => $sum('iur', $months), 'neto' => Q::round($y['F']['neto']),
                'netoTax' => Q::round($y['F']['net']), 'pkp' => $y['F']['pkp'], 'layers' => $y['F']['layers'], 'tax' => $y['tax'], 'terPaid' => $paid];
        } else {
            $f = $this->data->tax->yearly(array_map(fn ($m) => ['bruto' => $m['b'], 'iur' => $m['iur'], 'ter' => $m['w']], $months), $count, $status, $reason);
            $after = ['bruto' => $before['bruto'], 'pph' => $f['last'], 'tunj' => Q::n(0)];
            $detail = ['tunjYear' => Q::n(0), 'tax' => $f['taxDue']] + array_intersect_key($f, array_flip(['bruto', 'bj', 'iur', 'neto', 'netoTax', 'pkp', 'layers', 'terPaid']));
        }

        return ['ptkp' => $status, 'reason' => $reason, 'method' => $method, 'n' => $count, 'm1' => $from, 'm2' => $to, 'gap' => $gap ? sprintf('%d-%02d', $year, $firstPaid) : '',
            'period' => $c['period'], 'resign' => $c['resign_date'], 'before' => $before, 'after' => $after, 'source' => $source,
            'd' => $detail + ['pt' => $this->data->tax->free($status), 'months' => array_map(fn ($m) => ['p' => $m['p'], 'bruto' => Q::add($m['b'], $m['X']), 'thr' => $m['thr'], 'tunj' => $m['X'], 'iur' => $m['iur'], 'w' => $m['w']], $months)]];
    }

    private function resultCompany(int $employee, string $p): ?string
    {
        return $this->db()->table('payroll_results as r')->join('payroll_runs as p', 'p.id', '=', 'r.run_id')->where('r.employee_id', $employee)->where('p.type', 'Salary')
            ->where('p.period', $p)->where('r.status', 'Posted')->value('r.company_code');
    }

    private function source(array $months): string
    {
        return hash('sha256', json_encode(Q::plain(array_map(fn ($m) => [$m['p'], $m['b'], $m['X'], $m['C'], $m['iur'], $m['w'], $m['ptkp']], array_values($months)))));
    }

    /**
     * The paid months of the year up to $to: b = income without the tax allowance, X = tax allowance, C = income of which
     * the employee pays the tax, w = tax withheld.
     */
    private function months(int $employee, string $resign, string $to): array
    {
        $out = [];
        foreach ($this->paid([$employee])[$employee] ?? [] as $r) {
            // a THR / Bonus of the old HRIS (migrated) is already in the salary slip of its month there (the user's colleague, 12-12-2026)
            if ($r->status !== 'Posted' || substr($r->period, 0, 4) !== substr($resign, 0, 4) || $r->period > $to || ($r->type === 'THR' && $r->is_historical)) {
                continue;
            }
            $m = $out[$r->period] ?? ['p' => $r->period, 'b' => Q::n(0), 'X' => Q::n(0), 'C' => Q::n(0), 'iur' => Q::n(0), 'iurC' => Q::n(0), 'w' => Q::n(0), 'thr' => Q::n(0), 'gu' => false, 'ptkp' => null];
            $t = $this->payroll->totals($r);
            if ($r->type === 'THR') {
                // THR and bonus of a gross-up month are borne by the company, those of a netto month by the employee (the user's PPh Check sheet, 12-12-2026)
                foreach ($m['gu'] ? ['b', 'thr'] : ['b', 'C', 'thr', 'irr'] as $k) {
                    $m[$k] = Q::add($m[$k] ?? 0, $t['total']);
                }
            } else {
                $gu = $t['gu'] ?? null;
                $m['X'] = Q::n($gu['X'] ?? 0);
                $m['b'] = Q::add($m['b'], Q::sub($t['bruto'], $m['X']));
                $m['C'] = Q::add($m['C'], $gu ? $gu['N'] : $t['bruto']);
                $m['iur'] = Q::n($t['tkE']);
                $m['iurC'] = $gu ? Q::n(0) : Q::n($t['tkE']);
                $m['gu'] = (bool) $gu;
                $m['ptkp'] = $t['ptkp'];
            }
            $m['w'] = Q::add($m['w'], $t['pph']);
            $out[$r->period] = $m;
        }
        $out = $this->withIncome($employee, substr($resign, 0, 4), $to, $out);
        ksort($out);

        return array_values($out);
    }

    /**
     * A4-10 (the user, 17-12-2026): the months of the Approved PPh-21 Income Master are income of the employee in that month, as in
     * Display PPh-21 and the 1721-A1: a month without a salary result, or with Link to Payroll = No (the Income Master replaces the
     * payroll), counts with its bruto, pension and the PPh 21 (TER) of the Income Master. A THR of that month stays.
     */
    private function withIncome(int $employee, string $year, string $to, array $out): array
    {
        $store = app(\App\Services\Hris\ModuleStore::class);
        $rec = $store->query(IncomeMaster::COLLECTION)->where('status', 'Approved')->where('record_date', $year.'-01-01')->where('employee_id', $employee)->first();
        if ($rec === null) {
            return $out;
        }
        $this->data->load([$employee], $year);
        foreach (IncomeMaster::byMonth($store->fields($rec), $year) as $p => $m) {
            $salary = isset($out[$p]) && $out[$p]['ptkp'] !== null;
            if ($p > $to || ($salary && ! $this->data->incomeReplacesPayroll($employee, $p))) {
                continue;
            }
            $status = $this->data->taxStatus($employee, $p);
            $c = IncomeMaster::month($this->data->tax, $status, $m);
            $gu = $c['gu'] ?? null;
            $x = Q::n($gu['X'] ?? 0);
            $thr = $salary ? [] : ($out[$p] ?? []);
            $out[$p] = ['p' => $p, 'b' => Q::add($thr['b'] ?? 0, Q::sub($c['bruto'], $x)), 'X' => $x, 'C' => Q::add($thr['C'] ?? 0, $gu ? $gu['N'] : $c['bruto']),
                'iur' => Q::n($c['tkE']), 'iurC' => $gu ? Q::n(0) : Q::n($c['tkE']), 'w' => Q::add($thr['w'] ?? 0, $c['pph']), 'thr' => $thr['thr'] ?? Q::n(0),
                'irr' => $thr['irr'] ?? Q::n(0), 'gu' => (bool) $gu, 'ptkp' => $status, 'income' => true];
        }

        return $out;
    }

    /** @return array<int, object[]> */
    private function paid(array $employees): array
    {
        $out = [];
        foreach (array_chunk($employees, 500) as $part) {
            foreach ($this->db()->table('payroll_results as r')->join('payroll_runs as p', 'p.id', '=', 'r.run_id')->whereIn('r.employee_id', $part)->where('r.status', '<>', 'Replaced')
                ->whereIn('p.type', ['Salary', 'THR'])->orderBy('p.period')->orderBy('p.type')->get(['r.*', 'p.type', 'p.period', 'p.is_historical']) as $r) {
                $out[$r->employee_id][] = $r;
            }
        }

        return $out;
    }

    private function db()
    {
        return DB::connection('hris');
    }
}
