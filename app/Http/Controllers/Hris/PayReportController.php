<?php

namespace App\Http\Controllers\Hris;

use App\Services\Hris\Payroll\BankFile;
use App\Services\Hris\Payroll\WageType;
use App\Services\Hris\ReportData;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;

/**
 * Salary Payment, Payroll Report TER and Payroll Report Final one page at a time, made on the server (the user,
 * 16-12-2026: filters of business group, company, location and employment type, several values each, and the search of
 * one employee of the month). The screens read every employee of the month before; now the server filters the month,
 * adds up the whole filter and gives one page (25, 50 or 100 rows). Excel reads the pages with export=1 (up to 5,000 rows
 * a page). The numbers are those of the screens before: the TER/Final rows are the posted results of the month as
 * reports/payroll gives them, the Salary Payment rows are the bank file of the part (BankFile).
 *
 * The location is the payroll location of the month (payroll_results.payroll_location_code), the company and the
 * employment type are those of the month too; a result of before HRIS without them uses those of the employee.
 */
class PayReportController extends ReportController
{
    private const MENUS = ['/report_ter', '/report_final', '/rpt_salary_payment'];

    public function index(Request $request)
    {
        app(\App\Services\Hris\Transactions\PcnDue::class)->apply();
        $list = ['nullable', 'string', 'max:4000'];
        $v = $request->validate([
            'menu' => ['required', 'in:'.implode(',', self::MENUS)],
            'period' => ['nullable', 'regex:/^(19|20)\d{2}-(0[1-9]|1[0-2])$/'],
            'part' => ['nullable', 'string', 'max:50'],
            // several codes each, comma-separated; empty = all
            'bgs' => $list, 'cos' => $list, 'locs' => $list, 'types' => $list,
            'kpp' => ['nullable', 'string', 'max:50'],
            // one employee (Employee ID) of the month
            'emp' => ['nullable', 'string', 'max:30'],
            // the employees of the month whose Employee ID or name has this text (at most 20), for the employee search
            'suggest' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'size' => ['nullable', 'integer', 'min:1', 'max:5000'],
            'export' => ['nullable', 'in:1'],
            // 1 = only the months and the company/location pairs of the month, to show the filters before anything is read
            'meta' => ['nullable', 'in:1'],
        ]);
        $menu = $v['menu'];
        $this->allow($request, $menu, $this->schema->menus($menu)['open']);
        $pay = $menu === '/rpt_salary_payment';
        if ($pay) {
            // the bank file needs the Export button of Monthly Salary, as before (payroll/runs/{id}/bank-file)
            $this->allow($request, '/payroll_process', $this->schema->menus('/payroll_process')['edit'], 'Export');
        }
        $me = $this->user($request);
        $export = isset($v['export']);
        $size = (int) ($v['size'] ?? 25);
        if (! $export && ! in_array($size, [25, 50, 100], true)) {
            throw new HrisStop(422, 'SIZE', 'Show 25, 50 or 100 rows.');
        }
        $scope = $this->scope->employees($me)->select('employees.id');

        // the months: TER/Final the posted months, Salary Payment the months whose Upah or Non Upah payment is confirmed
        $runs = $pay ? $this->paidRuns($scope) : [];
        $periods = $pay ? array_values(array_unique(array_column($runs, 'period')))
            : $this->db()->table('payroll_results as r')->join('payroll_runs as p', 'p.id', '=', 'r.run_id')->where('p.type', 'Salary')->where('r.status', 'Posted')
                ->whereIn('r.employee_id', $scope)->distinct()->orderByDesc('p.period')->pluck('p.period')->all();
        $period = $v['period'] ?? ($periods[0] ?? substr(\App\Services\Hris\HrisTime::today(), 0, 7));
        $run = $this->db()->table('payroll_runs')->where('type', 'Salary')->where('period', $period)->orderBy('code')->first();
        if ($run) {
            $run = $this->payroll->withStatus($run);
        }
        // the part = a wage type of the month (code or name; the main type when none is chosen, the user 16-12-2026)
        $part = WageType::code($v['part'] ?? null) ?? $this->payroll->mainPart();
        if ($run && ! in_array($part, $this->payroll->parts($run), true)) {
            $part = $this->payroll->mainPart();
        }
        $head = ['periods' => $periods, 'period' => $period, 'runs' => $runs, 'part' => $pay ? $part : null,
            'run' => $run ? $this->runInfo($run) : null];

        if (isset($v['meta'])) {
            // the companies and payroll locations of the month, to offer the locations of the chosen companies
            $pairs = $run ? $this->db()->table('payroll_results as r')->join('employees as e', 'e.id', '=', 'r.employee_id')->where('r.run_id', $run->id)->where('r.status', 'Posted')
                ->whereIn('e.id', $scope)->selectRaw(BankFile::COMPANY.' co, '.BankFile::LOCATION.' loc')->distinct()->get()->map(fn ($x) => [(string) $x->co, (string) $x->loc])->all() : [];

            return $this->ok($head + ['pairs' => $pairs]);
        }

        $filter = function (Builder $q, bool $one = true) use ($v) {
            $codes = fn (string $k) => array_values(array_filter(array_map('trim', explode(',', (string) ($v[$k] ?? ''))), fn ($x) => $x !== ''));
            if ($bgs = $codes('bgs')) {
                $q->whereRaw(BankFile::COMPANY.' IN (SELECT record_key FROM master_records WHERE collection = ? AND JSON_UNQUOTE(JSON_EXTRACT(data, \'$.kode_grup_bisnis\')) IN ('.implode(',', array_fill(0, count($bgs), '?')).'))', array_merge(['/perusahaan'], $bgs));
            }
            foreach (['cos' => BankFile::COMPANY, 'locs' => BankFile::LOCATION, 'types' => BankFile::TYPE] as $k => $col) {
                if ($c = $codes($k)) {
                    $q->whereRaw($col.' IN ('.implode(',', array_fill(0, count($c), '?')).')', $c);
                }
            }
            if ($one && ($v['emp'] ?? '') !== '') {
                $q->where('e.employee_no', $v['emp']);
            }

            return $q;
        };
        $kpp = (string) ($v['kpp'] ?? '');
        $kppOf = fn (array $no) => $kpp === '' || $pay ? null : app(ReportData::class)->kpp($no);

        // the employee search: the employees of this month's report (and of the chosen filters), not every employee
        if (isset($v['suggest'])) {
            $t = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim($v['suggest'])).'%';
            $base = $pay ? ($run && $this->paid($run, $part) ? app(BankFile::class)->query($run, $part, $scope) : null)
                : ($run ? $this->results($run, $scope) : null);
            $found = $base ? $filter($base, false)->where(fn ($q) => $q->where('e.employee_no', 'like', $t)->orWhere('e.full_name', 'like', $t))
                ->reorder()->orderBy('e.employee_no')->distinct()->limit($kpp === '' ? 20 : 500)->get(['e.id', 'e.employee_no', 'e.full_name']) : collect();
            if ($k = $kppOf($found->pluck('employee_no', 'id')->all())) {
                $found = $found->filter(fn ($e) => ($k[$e->employee_no] ?? '') === $kpp);
            }

            return $this->ok($found->take(20)->map(fn ($e) => ['employee_no' => (string) $e->employee_no, 'full_name' => (string) $e->full_name])->values()->all());
        }

        if ($pay) {
            $out = $this->payments($run, $part, $scope, $filter, $size, (int) ($v['page'] ?? 1));
        } else {
            $out = $this->tax($menu, $run, $scope, $filter, $kpp, $kppOf, $size, (int) ($v['page'] ?? 1));
        }
        $this->atomic(fn () => $this->audit->add(['action' => $export ? 'Export' : 'Report', 'route' => $menu,
            'record' => $period.($pay ? ' '.$part : '').' page '.$out['page'].' of '.$out['pages'].($export ? ', '.count($out['rows']).' row(s)' : '')], $me));

        return $this->packed($request, $this->ok($head + $out));
    }

    /** The posted results of the run in the scope, in the order of reports/payroll. */
    private function results(object $run, Builder $scope): Builder
    {
        return $this->db()->table('payroll_results as r')->join('employees as e', 'e.id', '=', 'r.employee_id')->where('r.run_id', $run->id)->where('r.status', 'Posted')
            ->whereIn('e.id', $scope)->orderBy('r.id');
    }

    /** Payroll Report TER / Final: the rows of the screens before, the totals of the amount columns of the whole filter. */
    private function tax(string $menu, ?object $run, Builder $scope, callable $filter, string $kpp, callable $kppOf, int $size, int $page): array
    {
        $month = $run ? $this->results($run, $scope)->count() : 0;
        $list = $run ? $filter($this->results($run, $scope))->get(['r.*', 'e.employee_no', 'e.full_name']) : collect();
        if ($k = $kppOf($list->pluck('employee_no', 'employee_id')->all())) {
            $list = $list->filter(fn ($r) => ($k[$r->employee_no] ?? '') === $kpp)->values();
        }
        $names = [];
        foreach (array_unique(self::NAMES) as $collection) {
            $names[$collection] = $this->db()->table('master_records')->where('collection', $collection)->pluck('name', 'record_key')->all();
        }
        $items = $this->db()->table('master_records')->where('collection', '/komponen_gaji')->pluck('name', 'record_key')->all();
        $keep = ['ptkp', 'cat', 'bruto', 'rate', 'pph', 'basic', 'allow', 'gross', 'kesE', 'tkE', 'dt', 'loan', 'thp'];
        $rows = $list->map(function ($r) use ($run, $names, $items, $keep) {
            $x = $this->salary($run, $r, $names, $items);

            return ['nik' => (string) $x['nik'], 'nama' => (string) $x['nama'], 'nama_perusahaan' => (string) ($x['nama_perusahaan'] ?? ''),
                'calc' => array_intersect_key($x['calc'], array_flip($keep))];
        })->all();
        // the amount columns of the screens: TER Gross and PPh 21; Final every amount (BPJS = Kes + TK of the employee, PPh 21 0 when borne by the government)
        $num = fn ($x) => is_numeric($x) ? $x + 0 : 0;
        $cols = $menu === '/report_ter' ? ['bruto' => fn ($c) => $num($c['bruto'] ?? 0), 'pph' => fn ($c) => $num($c['pph'] ?? 0)]
            : ['basic' => fn ($c) => $num($c['basic'] ?? 0), 'allow' => fn ($c) => $num($c['allow'] ?? 0), 'gross' => fn ($c) => $num($c['gross'] ?? 0),
                'bpjs' => fn ($c) => $num($c['kesE'] ?? 0) + $num($c['tkE'] ?? 0), 'pph' => fn ($c) => ! empty($c['dt']) ? 0 : $num($c['pph'] ?? 0),
                'loan' => fn ($c) => $num($c['loan'] ?? 0), 'thp' => fn ($c) => $num($c['thp'] ?? 0)];
        $totals = array_map(fn () => 0, $cols);
        foreach ($rows as $r) {
            foreach ($cols as $k => $f) {
                $totals[$k] += $f($r['calc']);
            }
        }

        return $this->page(['month' => $month, 'totals' => $totals], $rows, $size, $page);
    }

    /** Salary Payment: the bank file of the part; the amount of every payment of the filter, the details of the page only. */
    private function payments(?object $run, string $part, Builder $scope, callable $filter, int $size, int $page): array
    {
        $file = app(BankFile::class);
        $paid = $run && $this->paid($run, $part);
        $month = $paid ? $file->query($run, $part, $scope)->count() : 0;
        $list = $paid ? $filter($file->query($run, $part, $scope))->get(BankFile::columns()) : collect();
        $sum = 0;
        foreach ($list as $p) {
            $sum += (float) $file->amount($p);
        }
        $out = $this->page(['month' => $month, 'paid' => $paid, 'totals' => ['amount' => $sum]], $list->all(), $size, $page);
        $out['rows'] = $out['rows'] ? $file->details($run, collect($out['rows']))->all() : [];

        return $out;
    }

    private function page(array $out, array $rows, int $size, int $page): array
    {
        $total = count($rows);
        $pages = max(1, (int) ceil($total / $size));
        $page = min(max(1, $page), $pages);

        return $out + ['total' => $total, 'page' => $page, 'size' => $size, 'pages' => $pages, 'rows' => array_slice($rows, ($page - 1) * $size, $size)];
    }

    private function paid(object $run, string $part): bool
    {
        return $this->payroll->partPaid($run, $part);
    }

    /** A run for the screen with its parts per wage type; nu_payment_date (the first part after the main type) stays for old screens. */
    private function runInfo(object $r): array
    {
        $parts = $this->payroll->partInfo($r);

        return ['id' => $r->id, 'status' => $r->status, 'parts' => $parts, 'nu_payment_date' => $parts[1]['payment_date'] ?? null];
    }

    /** The Salary runs whose Upah or Non Upah payment is confirmed, the latest first (the months of Salary Payment as before). */
    private function paidRuns(Builder $scope): array
    {
        $runs = $this->db()->table('payroll_runs')->where('type', 'Salary')->orderByDesc('period')->orderBy('code')->get()->map(fn ($r) => $this->payroll->withStatus($r));
        $has = $this->db()->table('payroll_results')->whereIn('run_id', $runs->pluck('id'))->where('status', '<>', 'Replaced')->whereIn('employee_id', $scope)->distinct()->pluck('run_id')->flip();

        return $runs->filter(fn ($r) => (! $r->is_historical || isset($has[$r->id])) && ($r->status === 'Paid' || array_filter($this->payroll->partInfo($r), fn ($p) => $p['payment_date'] !== null)))
            ->map(fn ($r) => $this->runInfo($r) + ['period' => $r->period])->values()->all();
    }
}
