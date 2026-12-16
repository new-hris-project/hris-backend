<?php

namespace App\Http\Controllers\Hris;

use App\Services\Hris\AccessService;
use App\Services\Hris\AuditService;
use App\Services\Hris\EmployeeScope;
use App\Services\Hris\Payroll\PayrollService;
use App\Services\Hris\Payroll\Rules;
use App\Services\Hris\ReportData;
use App\Services\Hris\SchemaService;
use App\Services\Hris\SessionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Posted payroll for the reports, in the form that the report screens use (payruns and thr of port 3100). The screens
 * make the reports with the same formulas as port 3100. Only posted results of employees in the data scope are given,
 * and every request is written in the audit.
 */
class ReportController extends HrisController
{
    protected const NAMES = ['company_code' => '/perusahaan', 'payroll_location_code' => '/lokasi', 'physical_location_code' => '/lokasi', 'department_code' => '/department',
        'job_title_code' => '/posisi', 'job_level_code' => '/tingkat_jabatan', 'employee_type_code' => '/tipe_karyawan'];

    public function __construct(SessionService $sessions, AuditService $audit, AccessService $access, protected EmployeeScope $scope,
        protected SchemaService $schema, protected PayrollService $payroll)
    {
        parent::__construct($sessions, $audit, $access);
    }

    public function payroll(Request $request)
    {
        // scheduled PCNs whose effective date has come are applied first (the user, 12-12-2026)
        app(\App\Services\Hris\Transactions\PcnDue::class)->apply();
        $v = $request->validate([
            'menu' => ['required', 'string', 'max:100'],
            'from' => ['required', 'regex:/^(19|20)\d{2}-(0[1-9]|1[0-2])$/'],
            'to' => ['required', 'regex:/^(19|20)\d{2}-(0[1-9]|1[0-2])$/'],
            // 1 = also the results that are not posted yet and the lines of the slip, to compare with another payroll before Post (needs Payroll Process)
            'compare' => ['nullable', 'in:1'],
            // 1 = only the months that have posted results, without the rows: the screens read the rows of a month when they show it
            'index' => ['nullable', 'in:1'],
            // only these fields of each row (a.b = field b of a), for a screen that adds up a year, e.g. Salary Analysis
            // only the rows of these employees (Employee IDs), for a screen of some employees: 1721-A1 cases, Tax Simulation;
            // a long list comes in the body of a POST
            'employees' => ['nullable', 'array', 'max:10000'],
            'employees.*' => ['string', 'max:30'],
            'fields' => ['nullable', 'string', 'max:1000', 'regex:/^[A-Za-z_]+(\.[A-Za-z_]+)?(,[A-Za-z_]+(\.[A-Za-z_]+)?)*$/'],
        ]);
        if (! array_key_exists($v['menu'], config('hris_reports'))) {
            throw new HrisStop(404, 'NOT_FOUND', 'This report is not found.');
        }
        // the list of the months without rows is small: two years at once
        if ($v['to'] < $v['from'] || Rules::months($v['from'], $v['to']) > (isset($v['index']) ? 24 : 12)) {
            throw new HrisStop(422, 'PERIOD', 'Use at most 13 months.');
        }
        $this->allow($request, $v['menu'], $this->schema->menus($v['menu'])['open']);
        // salaries only for a user with a payroll report: a report of other data (Report Builder, Facecard, PDC Report Builder)
        // does not open the payroll results by itself, and Payroll = No removes every payroll menu (pen test 13-12-2026)
        if (! in_array($v['menu'], config('hris.payroll_menus', []), true)) {
            $this->allow($request, $v['menu'], array_values(array_intersect(array_keys(config('hris_reports')), config('hris.payroll_menus', []))));
        }
        if (isset($v['compare'])) {
            $this->allow($request, '/payroll_process', $this->schema->menus('/payroll_process')['open']);
        }
        $me = $this->user($request);
        // Salary Analysis also shows a month that is generated and not posted yet, to check it before Post (the user, 12-12-2026)
        $v['draft'] = isset($v['compare']) || $v['menu'] === '/salary_analysis';

        if (isset($v['index'])) {
            return $this->packed($request, $this->ok($this->index($v, $me)));
        }

        return $this->packed($request, $this->ok($this->atomic(function () use ($v, $me) {
            $runs = $this->db()->table('payroll_runs')->whereIn('type', ['Salary', 'THR'])->whereBetween('period', [$v['from'], $v['to']])->orderBy('period')->orderBy('code')->get()->keyBy('id');
            $rows = $this->db()->table('payroll_results as r')->join('employees as e', 'e.id', '=', 'r.employee_id')->whereIn('r.run_id', $runs->keys())->whereIn('r.status', $v['draft'] ? ['Posted', 'Processed'] : ['Posted'])
                ->whereIn('e.id', $this->scope->employees($me)->select('employees.id'))->when(isset($v['employees']), fn ($q) => $q->whereIn('e.employee_no', $v['employees']))->orderBy('r.id')->get(['r.*', 'e.employee_no', 'e.full_name', 'e.religion_code as e_religion']);
            // THR Analysis as Blue (findings of THR, 12-12-2026): the KPP of today of each employee of a THR run
            $thrIds = $rows->filter(fn ($r) => ($runs[$r->run_id]->type ?? '') === 'THR')->pluck('employee_id')->unique()->values()->all();
            $kpp = [];
            foreach (array_chunk($thrIds, 1000) as $ids) {
                foreach ($this->db()->table('employee_assignments')->where('type', 'KPP')->where('is_active', 1)->whereIn('employee_id', $ids)
                    ->where(fn ($q) => $q->whereNull('effective_from')->orWhere('effective_from', '<=', now()->toDateString()))
                    ->orderBy('effective_from')->orderBy('id')->get(['employee_id', 'code']) as $a) {
                    $kpp[$a->employee_id] = (string) $a->code;
                }
            }
            $kppNames = $thrIds ? $this->db()->table('master_records')->where('collection', '/kpp')->pluck('name', 'record_key')->all() : [];
            $religions = $thrIds ? $this->db()->table('master_records')->where('collection', '/agama')->pluck('name', 'record_key')->all() : [];
            $names = [];
            foreach (array_unique(self::NAMES) as $collection) {
                $names[$collection] = $this->db()->table('master_records')->where('collection', $collection)->pluck('name', 'record_key')->all();
            }
            $items = $this->db()->table('master_records')->where('collection', '/komponen_gaji')->pluck('name', 'record_key')->all();
            // the Salary Slip prints the lines of the slip as the payroll saved them (UAT of the user, 04-12-2026)
            $out = ['payruns' => [], 'thr' => []];
            foreach ($rows->groupBy('run_id') as $id => $list) {
                $run = $runs[$id];
                $salary = $run->type === 'Salary';
                $entry = ['period' => $run->period, 'status' => $run->status, 'paid' => (string) $run->payment_date, 'transfer' => (string) $run->transfer_date,
                    'rows' => $list->map(fn ($r) => $this->only($salary ? $this->salary($run, $r, $names, $items, isset($v['compare']) || $v['menu'] === '/salary_slip') : $this->thr($run, $r, $names) + ['kode_kpp' => $kpp[$r->employee_id] ?? '', 'nama_kpp' => (string) ($kppNames[$kpp[$r->employee_id] ?? ''] ?? ''),
                        'kode_agama' => (string) ($r->e_religion ?? ''), 'nama_agama' => (string) ($religions[$r->e_religion ?? ''] ?? ($r->e_religion ?? '')), 'ptkp' => (string) ($r->tax_status_code ?? '')], $v['fields'] ?? null))->all()];
                if ($salary) {
                    $out['payruns'][] = $entry;
                } else {
                    // one THR run per month, as on port 3100
                    $at = array_search($run->period, array_column($out['thr'], 'period'), true);
                    $at === false ? $out['thr'][] = $entry : array_push($out['thr'][$at]['rows'], ...$entry['rows']);
                }
            }
            // the audit row last: it locks the audit chain until the commit, and a report of 3,200 employees takes seconds
            // (load test 13-12-2026: every change and every other report waited for it)
            $this->audit->add(['action' => 'Report', 'route' => $v['menu'], 'record' => $v['from'].' - '.$v['to']], $me);

            return $out;
        })));
    }

    /**
     * Rekap & Detail Upah / Non Upah as one page (the user, 15-12-2026: the screens read every employee of the month and
     * were slow). The server makes the whole report of the filter (month, category, search) and gives one page of rows,
     * the total line of the whole filter and the subtotals of the groups on the rows where a group ends. Excel reads the
     * pages with export=1 (up to 5,000 rows a page). The numbers are those of the screens before (WageReport).
     */
    public function wage(Request $request)
    {
        app(\App\Services\Hris\Transactions\PcnDue::class)->apply();
        $v = $request->validate([
            'menu' => ['required', 'in:/rpt_upah,/rpt_nonupah'],
            'period' => ['nullable', 'regex:/^(19|20)\d{2}-(0[1-9]|1[0-2])$/'],
            'cat' => ['nullable', 'string', 'max:100'],
            'tab' => ['nullable', 'in:rekap,detail'],
            'q' => ['nullable', 'string', 'max:100'],
            'sort' => ['nullable', 'in:group,nik,nama,thp'],
            'dir' => ['nullable', 'in:asc,desc'],
            'page' => ['nullable', 'integer', 'min:1'],
            'size' => ['nullable', 'integer', 'min:1', 'max:5000'],
            'export' => ['nullable', 'in:1'],
            // 1 = only the months and the categories, to show the filters before anything is read
            'meta' => ['nullable', 'in:1'],
        ]);
        $this->allow($request, $v['menu'], $this->schema->menus($v['menu'])['open']);
        $me = $this->user($request);
        $kind = $v['menu'] === '/rpt_upah' ? 'Upah' : 'Non Upah';
        $export = isset($v['export']);
        $size = (int) ($v['size'] ?? 25);
        if (! $export && ! in_array($size, [25, 50, 100], true)) {
            throw new HrisStop(422, 'SIZE', 'Show 25, 50 or 100 rows.');
        }
        $tab = $v['tab'] ?? 'rekap';
        $sort = $v['sort'] ?? 'group';
        $desc = ($v['dir'] ?? 'asc') === 'desc';
        $scope = $this->scope->employees($me)->select('employees.id');

        // the posted months of the employees in the scope, the latest first
        $periods = $this->db()->table('payroll_results as r')->join('payroll_runs as p', 'p.id', '=', 'r.run_id')->where('p.type', 'Salary')->where('r.status', 'Posted')
            ->whereIn('r.employee_id', $scope)->distinct()->orderByDesc('p.period')->pluck('p.period')->all();
        $period = $v['period'] ?? ($periods[0] ?? substr(\App\Services\Hris\HrisTime::today(), 0, 7));
        $cats = \App\Services\Hris\WageReport::categories();
        $cat = null;
        foreach ($cats as $c) {
            if ($c['kode'] === ($v['cat'] ?? '')) {
                $cat = $c;
            }
        }
        if (isset($v['meta'])) {
            return $this->ok(['periods' => $periods, 'period' => $period, 'cats' => array_map(fn ($c) => ['kode' => $c['kode'], 'nama' => $c['nama']], $cats)]);
        }

        $report = new \App\Services\Hris\WageReport();
        $runs = $this->db()->table('payroll_runs')->where('type', 'Salary')->where('period', $period)->get()->keyBy('id');
        $results = $this->db()->table('payroll_results as r')->join('employees as e', 'e.id', '=', 'r.employee_id')->whereIn('r.run_id', $runs->keys())->where('r.status', 'Posted')
            ->whereIn('e.id', $scope)->orderBy('r.id')->get(['r.*', 'e.employee_no', 'e.full_name', 'e.company_code as e_company', 'e.payroll_location_code as e_location',
                'e.job_level_code as e_level', 'e.join_date as e_join', 'e.resign_date as e_resign']);
        $names = [];
        foreach (array_unique(self::NAMES) as $collection) {
            $names[$collection] = $this->db()->table('master_records')->where('collection', $collection)->pluck('name', 'record_key')->all();
        }
        $items = $this->db()->table('master_records')->where('collection', '/komponen_gaji')->pluck('name', 'record_key')->all();
        $rows = $results->map(fn ($r) => $this->salary($runs[$r->run_id], $r, $names, $items) + ['e' => ['company_code' => $r->e_company, 'payroll_location_code' => $r->e_location,
            'job_level_code' => $r->e_level, 'join_date' => (string) $r->e_join, 'resign_date' => (string) $r->e_resign]])->all();
        $D = $report->build($rows, $kind, $cat);
        $employees = count($D['all']);

        // the search, before the groups and the totals
        $q = mb_strtolower(trim((string) ($v['q'] ?? '')));
        $A = $D['all'];
        $G0 = $report->groups($A);
        $coName = [];
        foreach ($G0 as $g) {
            $coName[$g['co']] = $g['coName'];
        }
        if ($q !== '') {
            $A = array_values(array_filter($A, fn ($r) => str_contains(mb_strtolower($tab === 'detail' ? $r['x']['nik'].' '.$r['x']['nama']
                : $r['co'].' '.($coName[$r['co']] ?? '').' '.$r['loc'].' '.$r['locName']), $q)));
        }
        $G = $report->groups($A);
        $line = fn (array $X) => \App\Services\Hris\WageReport::line($D, $X);

        $list = [];
        foreach ($G as $ci => $c) {
            $all = array_merge(...array_map(fn ($l) => $l['emps'], $c['locs']));
            foreach ($c['locs'] as $li => $l) {
                if ($tab === 'rekap') {
                    $list[] = ['co' => $c['co'], 'coName' => $c['coName'], 'ci' => $ci + 1, 'li' => $li + 1, 'loc' => $l['loc'], 'locName' => $l['locName'], 'n' => count($l['emps']),
                        'line' => $line($l['emps']), 'thp' => array_sum(array_column($l['emps'], 'thp')), 'newC' => $li === 0, 'subC' => $li === count($c['locs']) - 1 ? $line($all) : null];

                    continue;
                }
                foreach ($l['emps'] as $i => $r) {
                    $x = $r['x'];
                    $endL = $i === count($l['emps']) - 1;
                    $list[] = ['co' => $c['co'], 'coName' => $c['coName'], 'ci' => $ci + 1, 'li' => $li + 1, 'i' => $i + 1, 'loc' => $l['loc'], 'locName' => $l['locName'],
                        'nik' => (string) $x['nik'], 'nama' => (string) $x['nama'], 'lvl' => (string) (($x['kode_tingkat_jabatan'] ?? '') !== '' ? $x['kode_tingkat_jabatan'] : $x['e']['job_level_code']),
                        'join' => (string) (($x['tanggal_bergabung'] ?? '') !== '' ? $x['tanggal_bergabung'] : $x['e']['join_date']),
                        'end' => (string) (($x['tanggal_resign'] ?? '') !== '' ? $x['tanggal_resign'] : $x['e']['resign_date']),
                        'line' => $line([$r]), 'thp' => $r['thp'], 'newC' => $li === 0 && $i === 0, 'newL' => $i === 0,
                        'subL' => $endL ? $line($l['emps']) : null, 'subC' => $endL && $li === count($c['locs']) - 1 ? $line($all) : null];
                }
            }
        }
        // another order than the groups: a plain list, without the subtotals of the groups
        if ($sort !== 'group') {
            $key = $sort === 'nik' && $tab === 'rekap' ? 'loc' : ($sort === 'nama' && $tab === 'rekap' ? 'locName' : $sort);
            usort($list, fn ($a, $b) => ($key === 'thp' ? $a['thp'] <=> $b['thp'] : \App\Services\Hris\WageReport::text((string) $a[$key], (string) $b[$key])) * ($desc ? -1 : 1));
            $list = array_map(fn ($r) => array_replace($r, ['newC' => false, 'newL' => false, 'subL' => null, 'subC' => null]), $list);
        } elseif ($desc) {
            $list = array_reverse($list);
            $list = array_map(fn ($r) => array_replace($r, ['newC' => false, 'newL' => false, 'subL' => null, 'subC' => null]), $list);
        }
        $total = count($list);
        $pages = max(1, (int) ceil($total / $size));
        $page = min((int) ($v['page'] ?? 1), $pages);
        $out = ['periods' => $periods, 'period' => $period, 'kind' => $kind, 'cats' => array_map(fn ($c) => ['kode' => $c['kode'], 'nama' => $c['nama']], $cats),
            'cat' => $cat ? ['kode' => $cat['kode'], 'nama' => $cat['nama'], 'grp' => $cat['grp'], 'reg' => $cat['reg']] : null, 'tab' => $tab, 'inc' => $D['inc'], 'ded' => $D['ded'],
            'employees' => $employees, 'matched' => count($A), 'total' => $total, 'page' => $page, 'size' => $size, 'pages' => $pages,
            'rows' => array_slice($list, ($page - 1) * $size, $size), 'totals' => $line($A)];
        $this->atomic(fn () => $this->audit->add(['action' => $export ? 'Export' : 'Report', 'route' => $v['menu'],
            'record' => $period.($cat ? ' '.$cat['kode'] : '').' '.$tab.' page '.$page.' of '.$pages.($export ? ', '.count($out['rows']).' row(s)' : '')], $me));

        return $this->packed($request, $this->ok($out));
    }

    /**
     * The months of the report without their rows, in the same form and order as payroll() gives them: a month is in the
     * list when it has a posted result of an employee in the data scope. 'n' is the number of those results.
     */
    private function index(array $v, object $me): array
    {
        $runs = $this->db()->table('payroll_runs')->whereIn('type', ['Salary', 'THR'])->whereBetween('period', [$v['from'], $v['to']])->orderBy('period')->orderBy('code')->get()->keyBy('id');
        $count = $this->db()->table('payroll_results as r')->whereIn('r.run_id', $runs->keys())->whereIn('r.status', $v['draft'] ? ['Posted', 'Processed'] : ['Posted'])
            ->whereIn('r.employee_id', $this->scope->employees($me)->select('employees.id'))->groupBy('r.run_id')->selectRaw('r.run_id, MIN(r.id) first, COUNT(*) n')->get()->sortBy('first');
        $out = ['payruns' => [], 'thr' => []];
        // the order of payroll(): the runs in the order of their first result
        foreach ($count as $c) {
            $run = $runs[$c->run_id];
            $entry = ['period' => $run->period, 'status' => $run->status, 'paid' => (string) $run->payment_date, 'transfer' => (string) $run->transfer_date, 'rows' => [], 'n' => (int) $c->n];
            if ($run->type === 'Salary') {
                $out['payruns'][] = $entry;
            } else {
                $at = array_search($run->period, array_column($out['thr'], 'period'), true);
                $at === false ? $out['thr'][] = $entry : $out['thr'][$at]['n'] += $entry['n'];
            }
        }

        return $out;
    }

    /** The fields asked for of a row; without a list the whole row. */
    private function only(array $row, ?string $fields): array
    {
        if ($fields === null) {
            return $row;
        }
        $out = [];
        foreach (explode(',', $fields) as $f) {
            [$a, $b] = array_pad(explode('.', $f, 2), 2, null);
            if ($b === null) {
                if (array_key_exists($a, $row)) {
                    $out[$a] = $row[$a];
                }
            } elseif (is_array($row[$a] ?? null) && array_key_exists($b, $row[$a])) {
                $out[$a][$b] = $row[$a][$b];
            }
        }

        return $out;
    }

    /** A large answer goes compressed when the browser accepts it (a month of payroll is a few MB of JSON). */
    protected function packed(Request $request, JsonResponse $response): Response
    {
        $body = (string) $response->getContent();
        if (strlen($body) < 20000 || ! str_contains((string) $request->headers->get('Accept-Encoding'), 'gzip') || ! function_exists('gzencode')) {
            return $response;
        }
        $response->setContent(gzencode($body, 5));
        $response->headers->set('Content-Encoding', 'gzip');
        $response->headers->set('Vary', 'Accept-Encoding');
        $response->headers->remove('Content-Length');

        return $response;
    }

    /** The other lists of a report, such as the tax offices or the loans. */
    public function data(Request $request, ReportData $data)
    {
        // scheduled PCNs whose effective date has come are applied first (the user, 12-12-2026)
        app(\App\Services\Hris\Transactions\PcnDue::class)->apply();
        $menu = $request->validate(['menu' => ['required', 'string', 'max:100']])['menu'];
        $parts = config('hris_reports')[$menu] ?? throw new HrisStop(404, 'NOT_FOUND', 'This report is not found.');
        $this->allow($request, $menu, $this->schema->menus($menu)['open']);
        if (array_intersect(['identity', 'tax_numbers'], $parts)) {
            $this->allow($request, $menu, $this->schema->menus($menu)['open'], 'Export');
        }
        $me = $this->user($request);

        return $this->packed($request, $this->ok($this->atomic(function () use ($menu, $parts, $data, $me) {
            $out = $data->get($me, $parts);
            // the audit row last (it locks the audit chain until the commit)
            $this->audit->add(['action' => 'Report Data', 'route' => $menu, 'record' => $parts ? implode(', ', $parts) : '-'], $me);

            return $out;
        })));
    }

    /** The details of the employee in that month. An imported result has them as they were saved. */
    private function row(object $run, object $r, array $names, array $saved): array
    {
        $name = fn (string $c) => $r->{$c} === null ? '' : ($names[self::NAMES[$c]][$r->{$c}] ?? $r->{$c});
        // an imported month may hold a code where the name belongs (UAT 04-12-2026: codes and names mixed): the master name, else the name of the result's code
        foreach (['nama_department' => 'department_code', 'nama_perusahaan' => 'company_code', 'nama_lokasi_fisik' => 'physical_location_code',
            'nama_lokasi_payroll' => 'payroll_location_code', 'nama_posisi' => 'job_title_code', 'tingkat_jabatan' => 'job_level_code', 'tipe_karyawan' => 'employee_type_code'] as $f => $c) {
            $v = $saved[$f] ?? null;
            if (is_string($v) && $v !== '' && (isset($names[self::NAMES[$c]][$v]) || preg_match('/^[0-9.\-]{4,}$/', $v))) {
                $saved[$f] = $names[self::NAMES[$c]][$v] ?? $name($c);
            }
        }

        return $saved + ['tanggal_posting' => substr((string) $r->posted_at, 0, 10), 'tanggal_periode' => Rules::last($run->period), 'tanggal_bergabung' => (string) $r->join_date,
            'tanggal_resign' => (string) $r->resign_date, 'kode_perusahaan' => (string) $r->company_code, 'nama_perusahaan' => $name('company_code'),
            'kode_lokasi_payroll' => (string) $r->payroll_location_code, 'nama_lokasi_payroll' => $name('payroll_location_code'), 'kode_posisi' => (string) $r->job_title_code,
            'nama_posisi' => $name('job_title_code'), 'nama_department' => $name('department_code'), 'nama_lokasi_fisik' => $name('physical_location_code'),
            'tingkat_jabatan' => $name('job_level_code'), 'tipe_karyawan' => $name('employee_type_code'), 'kode_tingkat_jabatan' => (string) $r->job_level_code,
            'kode_tipe_karyawan' => (string) $r->employee_type_code, 'kode_department' => (string) $r->department_code, 'kode_lokasi_fisik' => (string) $r->physical_location_code,
            // the job of the month as the payroll saved it (the user, 11-12-2026): a later PCN does not change the report of this month
            'kode_cost_center' => (string) $r->cost_center_code] + ['nik' => $r->employee_no, 'nama' => $r->full_name, 'is_posted' => $r->status === 'Posted' ? 'Yes' : 'No'];
    }

    protected function salary(object $run, object $r, array $names, array $items, bool $slip = false): array
    {
        $calc = $this->payroll->totals($r);
        // the lines of the slip [item, kind, amount] as the slip shows them, to compare with another payroll
        $lines = $slip ? array_map(fn ($x) => [$x[0], $x[1], (float) (string) $x[2]], \App\Services\Hris\Payroll\PayrollService::slip($run->type, $calc)) : null;
        $saved = $calc['row'] ?? [];
        unset($calc['row']);
        // [name, amount, code]; an imported result already has this form
        $calc['comp'] = array_map(fn ($c) => isset($c[2]) || ! isset($items[$c[0]]) ? $c : [$items[$c[0]], $c[1], $c[0]], $calc['comp'] ?? []);
        $calc = $this->numbers($calc);

        return $this->row($run, $r, $names, $saved) + ['upah' => $calc['basic'], 'calc' => $calc] + ($lines === null ? [] : ['slip' => $lines, 'status' => $r->status]);
    }

    private function thr(object $run, object $r, array $names): array
    {
        $t = $this->payroll->totals($r);
        $saved = $t['row'] ?? ['thr_name' => $t['name'] ?? '', 'nama_grup_tunjangan' => $t['name'] ?? '', 'thr_kode' => $run->code] + array_intersect_key($t, array_flip(['mos', 'days', 'base', 'factor', 'cat', 'rate']));

        // paid after the resign month: as a Mantan Pegawai (BP 21, not in the 1721-A1) or taxed again in the year (in the A1; the user, 12-12-2026)
        return $this->numbers(['upah' => $t['total'], 'pph' => $t['pph'], 'parts' => $t['parts']] + $this->row($run, $r, $names, $saved))
            + ['mantan' => isset($t['mantan']), 'refinal' => $t['refinal']['to'] ?? false];
    }

    /** Amounts as numbers for the screens. Codes and IDs stay text. */
    private function numbers(array $v): array
    {
        $text = ['nik', 'nama', 'cat', 'ptkp', 'thr_kode', 'code', 'kode_perusahaan', 'kode_lokasi_payroll', 'kode_posisi', 'kode_tingkat_jabatan', 'kode_tipe_karyawan', 'hist', 'cnb',
            'kode_department', 'kode_lokasi_fisik', 'kode_cost_center'];
        foreach ($v as $k => $x) {
            if (is_array($x)) {
                // an item row: only the amount is a number
                $item = in_array($k, ['comp', 'parts'], true);
                $v[$k] = $item ? array_map(fn ($c) => array_replace($c, [1 => $c[1] + 0]), $x) : ($k === 'cnb' ? $x : $this->numbers($x));
            } elseif (is_string($x) && ! in_array($k, $text, true) && ! str_starts_with((string) $k, 'nama') && preg_match('/^-?\d+(\.\d+)?$/', $x)) {
                $v[$k] = $x + 0;
            }
        }

        return $v;
    }
}
