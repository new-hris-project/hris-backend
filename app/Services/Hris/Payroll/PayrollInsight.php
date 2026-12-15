<?php

namespace App\Services\Hris\Payroll;

use App\Services\Hris\EmployeeScope;
use App\Services\Hris\PolicyService;
use App\Services\Hris\SalaryVault;
use Illuminate\Support\Facades\DB;

/**
 * Value-added views for management (the user, 15-12-2026), read only:
 * - the employee checks of the Payroll Closing Checklist: the problems of a month before Post (no bank account, no NPWP, no BPJS TK / Kesehatan record,
 *   basic salary 0, THP zero or less, active but not generated, THP changed by more than X% against the month before). It does not block Post.
 * - Payroll this month vs last month: per salary item the totals of both months, the difference and %, and per item the employees
 *   with the biggest difference; also the employees who are new or who left.
 * The months are read from payroll_results (Processed and Posted, never Replaced) of the Salary runs, in the data scope of the user.
 */
class PayrollInsight
{
    /** the choices of "THP changed by more than X%" (Payroll Policy › check_pct) */
    public const PCTS = ['5', '10', '15', '20', '25', '30', '50'];

    public const PROBLEMS = [
        'not_generated' => 'Active in the month but not generated',
        'no_bank' => 'No bank account',
        'no_npwp' => 'No NPWP',
        'no_bpjs_tk' => 'No BPJS TK record (JHT, JKK/JKM, JP)',
        'no_bpjs_kes' => 'No BPJS Kesehatan record',
        'basic_zero' => 'Basic salary 0',
        'thp_negative' => 'THP zero or less',
        'pay_change' => 'THP changed by more than X% vs last month',
    ];

    public function __construct(private PayrollService $payroll, private EmployeeScope $scope, private PolicyService $policies, private SalaryVault $vault)
    {
    }

    public function pct(): int
    {
        $v = (string) $this->policies->value('pay', 'check_pct');

        return in_array($v, self::PCTS, true) ? (int) $v : 20;
    }

    public static function previous(string $period): string
    {
        return date('Y-m', strtotime($period.'-01 -1 month'));
    }

    /**
     * The visible results of the Salary runs of a month, per employee: the items of the slip (code => amount), THP, basic salary.
     *
     * @return array<int, array{no:string, name:string, co:string, status:string, items:array<string,string>, kinds:array<string,string>, thp:string, basic:string}>
     */
    public function month(object $user, string $period, ?string $company = null): array
    {
        $all = $this->whole($period);
        if (! $all) {
            return [];
        }
        $seen = [];
        foreach (array_chunk(array_keys($all), 2000) as $part) {
            $seen += $this->scope->employees($user)->whereIn('employees.id', $part)->pluck('employees.id', 'employees.id')->all();
        }

        return array_filter(array_intersect_key($all, $seen), fn ($e) => $company === null || $company === '' || $e['co'] === $company);
    }

    /**
     * Every result of the month, read once per state of the results: decrypting 3,000+ results takes seconds (UAT 15-12-2026: 10 s a
     * click), so the month is kept sealed (SalaryVault) in storage/app/insight and read again only when a result changes
     * (count, last id, last change and versions of the results of the month).
     */
    private function whole(string $period): array
    {
        $db = DB::connection('hris');
        $runs = $db->table('payroll_runs')->where('type', 'Salary')->where('period', $period)->orderBy('id')->get();
        if ($runs->isEmpty()) {
            return [];
        }
        $f = $db->table('payroll_results')->whereIn('run_id', $runs->pluck('id'))
            ->selectRaw("COUNT(*) n, MAX(id) id, MAX(updated_at) u, MAX(created_at) c, SUM(version) v, SUM(status = 'Posted') p")->first();
        $mark = sha1(json_encode([$period, $runs->pluck('version', 'id'), $f, $db->table('employees')->max('updated_at')]));
        $dir = storage_path('app/insight');
        $file = $dir.'/'.$db->getDatabaseName().'-'.$period.'-'.$mark.'.bin';
        $purpose = 'payroll_insight.month|'.$period;
        try {
            if (is_file($file) && ($json = $this->vault->open($purpose, (string) file_get_contents($file))) !== null) {
                return json_decode($json, true, 64, JSON_THROW_ON_ERROR);
            }
        } catch (\Throwable) {
            // a file that cannot be opened is made again
        }
        $out = [];
        foreach ($runs as $run) {
            $this->payroll->results($run)->join('employees as e', 'e.id', '=', 'payroll_results.employee_id')
                ->select(['payroll_results.*', 'e.employee_no', 'e.full_name'])->orderBy('payroll_results.id')
                ->chunk(500, function ($rows) use (&$out) {
                    foreach ($rows as $r) {
                        $t = $this->payroll->totals($r);
                        $x = $out[$r->employee_id] ??= ['no' => (string) $r->employee_no, 'name' => (string) $r->full_name, 'co' => (string) $r->company_code, 'status' => $r->status,
                            'items' => [], 'kinds' => [], 'thp' => '0', 'basic' => '0'];
                        foreach (PayrollService::slip('Salary', $t) as [$code, $kind, $amount]) {
                            $x['items'][$code] = Q::text(Q::add($x['items'][$code] ?? 0, $amount));
                            $x['kinds'][$code] = $kind;
                        }
                        $x['thp'] = Q::text(Q::add($x['thp'], $t['thp'] ?? 0));
                        $x['basic'] = Q::text(Q::add($x['basic'], $t['basic'] ?? 0));
                        $x['status'] = $r->status === 'Processed' ? 'Processed' : $x['status'];
                        $out[$r->employee_id] = $x;
                    }
                });
        }
        if (! is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        foreach (glob($dir.'/'.$db->getDatabaseName().'-'.$period.'-*.bin') ?: [] as $old) {
            @unlink($old);
        }
        @file_put_contents($file, $this->vault->seal($purpose, json_encode($out, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)), LOCK_EX);

        return $out;
    }

    /** the employees eligible for the month by the payroll rules and in the data scope, without a result yet (as the Generate tab) */
    public function notGenerated(object $user, string $period, array $done): array
    {
        $data = app(PayrollData::class)->load([], substr($period, 0, 4));
        $out = [];
        foreach ($this->scope->employees($user)->orderBy('employees.employee_no')->get(['employees.id', 'employees.employee_no', 'employees.full_name', 'employees.company_code',
            'employees.join_date', 'employees.resign_date', 'employees.employment_status']) as $e) {
            if (! isset($done[$e->id]) && $data->rules->eligible(['join' => $e->join_date, 'resign' => $e->resign_date, 'active' => $e->employment_status === 'Active'], $period)) {
                $out[$e->id] = ['no' => (string) $e->employee_no, 'name' => (string) $e->full_name, 'co' => (string) $e->company_code];
            }
        }

        return $out;
    }

    /**
     * The Pre-payroll Check of a month: the counts per problem and one page of the employees of a problem.
     *
     * @return array{period:string, previous:string, pct:int, pcts:array, generated:int, problems:array, problem:?string, total:int, rows:array}
     */
    public function check(object $user, string $period, ?string $problem, int $page, int $limit): array
    {
        $t = microtime(true);
        $ms = [];
        $lap = function (string $k) use (&$t, &$ms) {
            $ms[$k] = (int) round((microtime(true) - $t) * 1000);
            $t = microtime(true);
        };
        $now = $this->month($user, $period);
        $last = $this->month($user, self::previous($period));
        $lap('results');
        $missing = $this->notGenerated($user, $period, $now);
        $lap('not_generated');
        $people = $now + $missing;
        $ids = array_keys($people);
        $db = DB::connection('hris');
        $bank = $npwp = $tk = $kes = [];
        foreach (array_chunk($ids, 1000) as $part) {
            $bank += $db->table('employee_bank_accounts')->whereIn('employee_id', $part)->where('is_active', true)->whereNull('deleted_at')
                ->where(fn ($q) => $q->where('account_type', 'CASH')->orWhereNotNull('account_hash'))->pluck('employee_id', 'employee_id')->all();
            $npwp += $db->table('employees')->whereIn('id', $part)->where(fn ($q) => $q->whereNotNull('tax_number_hash')->orWhere('ktp_as_npwp', true))->pluck('id', 'id')->all();
            $tk += $db->table('employee_assignments')->whereIn('employee_id', $part)->where('type', 'BPJS_EMPLOYMENT')->where('is_active', true)->pluck('employee_id', 'employee_id')->all();
            $kes += $db->table('employee_assignments')->whereIn('employee_id', $part)->where('type', 'BPJS_HEALTH')->where('is_active', true)->pluck('employee_id', 'employee_id')->all();
        }
        $lap('bank_npwp_bpjs');
        $base = [];
        foreach (array_chunk(array_keys($missing), 1000) as $part) {
            foreach ($db->table('employees')->whereIn('id', $part)->get(['id', 'base_salary_encrypted']) as $e) {
                $base[$e->id] = $e->base_salary_encrypted ? (string) $this->vault->open('employees.base_salary|'.$e->id, $e->base_salary_encrypted) : '0';
            }
        }
        $pct = $this->pct();
        $found = array_fill_keys(array_keys(self::PROBLEMS), []);
        $row = fn (int $id, string $what, array $more = []) => ['employee_id' => $id, 'employee_no' => $people[$id]['no'], 'full_name' => $people[$id]['name'],
            'company_code' => $people[$id]['co'], 'generated' => isset($now[$id]), 'what' => $what] + $more;
        foreach ($people as $id => $p) {
            if (isset($missing[$id])) {
                $found['not_generated'][] = $row($id, 'No result in the Monthly Salary of the month');
            }
            if (! isset($bank[$id])) {
                $found['no_bank'][] = $row($id, 'No active bank account (or Cash) in Bank Account');
            }
            if (! isset($npwp[$id])) {
                $found['no_npwp'][] = $row($id, 'No NPWP and KTP as NPWP is not set');
            }
            if (! isset($tk[$id])) {
                $found['no_bpjs_tk'][] = $row($id, 'No active BPJS TK record');
            }
            if (! isset($kes[$id])) {
                $found['no_bpjs_kes'][] = $row($id, 'No active BPJS Kesehatan record (member or not member)');
            }
            $basic = isset($now[$id]) ? $p['basic'] : ($base[$id] ?? '0');
            if (! is_numeric($basic) || Q::zero($basic)) {
                $found['basic_zero'][] = $row($id, isset($now[$id]) ? 'Basic salary (I01) of the result is 0' : 'Basic salary of the employee is 0');
            }
            if (isset($now[$id]) && Q::cmp($p['thp'], 0) <= 0) {
                $found['thp_negative'][] = $row($id, 'THP of the result is zero or less', ['this' => $p['thp']]);
            }
            if (isset($now[$id], $last[$id]) && Q::cmp($last[$id]['thp'], 0) > 0) {
                $ch = ((float) $p['thp'] - (float) $last[$id]['thp']) / (float) $last[$id]['thp'] * 100;
                if (abs($ch) > $pct) {
                    $found['pay_change'][] = $row($id, 'THP '.($ch > 0 ? 'up' : 'down').' '.number_format(abs($ch), 1).'%', ['this' => $p['thp'], 'last' => $last[$id]['thp'], 'pct' => round($ch, 1)]);
                }
            }
        }
        $lap('basic_thp_change');
        usort($found['pay_change'], fn ($a, $b) => abs($b['pct']) <=> abs($a['pct']));
        $problems = [];
        foreach (self::PROBLEMS as $k => $label) {
            $problems[] = ['key' => $k, 'label' => $k === 'pay_change' ? "THP changed by more than $pct% vs last month" : $label, 'count' => count($found[$k])];
        }
        $problem = $problem ?? (collect($problems)->firstWhere('count', '>', 0)['key'] ?? 'not_generated');
        $list = $found[$problem] ?? [];

        return ['period' => $period, 'previous' => self::previous($period), 'pct' => $pct, 'pcts' => self::PCTS, 'generated' => count($now), 'posted' => count(array_filter($now, fn ($e) => $e['status'] === 'Posted')), 'employees' => count($people),
            'problems' => $problems, 'problem' => $problem, 'ms' => $ms, 'total' => count($list), 'rows' => array_slice($list, ($page - 1) * $limit, $limit)];
    }

    /** @return array<string, string> code => name of a master */
    private function names(string $collection): array
    {
        return DB::connection('hris')->table('master_records')->where('collection', $collection)->pluck('name', 'record_key')->map(fn ($x) => (string) $x)->all();
    }

    /**
     * Payroll this month vs last month: per salary item the totals, the difference and %.
     */
    public function compare(object $user, string $period, ?string $company): array
    {
        $prev = self::previous($period);
        $now = $this->month($user, $period, $company);
        $last = $this->month($user, $prev, $company);
        $names = $this->names('/komponen_gaji');
        $items = [];
        foreach ([[$now, 'this'], [$last, 'last']] as [$m, $side]) {
            foreach ($m as $e) {
                foreach ($e['items'] as $code => $amount) {
                    $i = $items[$code] ??= ['code' => (string) $code, 'name' => $names[$code] ?? '', 'kind' => $e['kinds'][$code], 'this' => '0', 'last' => '0', 'employees_this' => 0, 'employees_last' => 0];
                    $i[$side] = bcadd($i[$side], (string) $amount, 6);
                    $i['employees_'.$side]++;
                    $items[$code] = $i;
                }
            }
        }
        $order = ['Income' => 0, 'Deduction' => 1, 'Tax' => 1, 'Employer' => 2];
        uasort($items, fn ($a, $b) => [$order[$a['kind']] ?? 3, $a['code']] <=> [$order[$b['kind']] ?? 3, $b['code']]);
        $items = array_values(array_map(function ($i) {
            $i['this'] = Q::text($i['this']);
            $i['last'] = Q::text($i['last']);

            return $i + self::diff($i['this'], $i['last']);
        }, $items));
        $sum = fn (array $m) => Q::text(array_reduce($m, fn ($s, $e) => bcadd($s, (string) $e['thp'], 6), '0'));
        // the companies of the employees the user may see in both months (any company, not only the chosen one)
        $codes = array_values(array_unique(array_filter(array_column($this->month($user, $period) + $this->month($user, $prev), 'co'))));
        $co = $this->names('/perusahaan');
        sort($codes);

        return ['period' => $period, 'previous' => $prev, 'company' => $company,
            'companies' => array_map(fn ($c) => ['code' => (string) $c, 'name' => $co[$c] ?? ''], $codes),
            'employees_this' => count($now), 'employees_last' => count($last), 'new' => count(array_diff_key($now, $last)), 'left' => count(array_diff_key($last, $now)),
            'thp' => ['this' => $sum($now), 'last' => $sum($last)] + self::diff($sum($now), $sum($last)), 'items' => $items];
    }

    /** @return array{diff:string, pct:?float} */
    private static function diff(string $now, string $last): array
    {
        return ['diff' => Q::text(Q::sub($now, $last)), 'pct' => Q::zero($last) ? null : round(((float) $now - (float) $last) / abs((float) $last) * 100, 1)];
    }

    /**
     * The employees of one item with the biggest difference (show = diff), or the employees who are new this month (new) or
     * who left (left: in last month, not in this month). One page.
     */
    public function employees(object $user, string $period, ?string $company, ?string $item, string $show, int $page, int $limit): array
    {
        $now = $this->month($user, $period, $company);
        $last = $this->month($user, self::previous($period), $company);
        $rows = [];
        $amount = fn (?array $e) => $e === null ? '0' : ($item !== null && $item !== '' ? ($e['items'][$item] ?? '0') : $e['thp']);
        $ids = match ($show) {
            'new' => array_keys(array_diff_key($now, $last)),
            'left' => array_keys(array_diff_key($last, $now)),
            default => array_keys($now + $last),
        };
        foreach ($ids as $id) {
            $e = $now[$id] ?? $last[$id];
            $a = $amount($now[$id] ?? null);
            $b = $amount($last[$id] ?? null);
            if ($show === 'diff' && Q::zero(Q::sub($a, $b))) {
                continue;
            }
            $rows[] = ['employee_no' => $e['no'], 'full_name' => $e['name'], 'company_code' => $e['co'], 'in' => isset($now[$id], $last[$id]) ? 'Both' : (isset($now[$id]) ? 'New' : 'Left'),
                'this' => $a, 'last' => $b] + self::diff($a, $b);
        }
        usort($rows, fn ($x, $y) => [abs((float) $y['diff']), $x['employee_no']] <=> [abs((float) $x['diff']), $y['employee_no']]);
        $names = $this->names('/komponen_gaji');

        return ['period' => $period, 'previous' => self::previous($period), 'item' => $item, 'item_name' => $item ? ($names[$item] ?? '') : '', 'show' => $show,
            'total' => count($rows), 'rows' => array_slice($rows, ($page - 1) * $limit, $limit)];
    }
}
