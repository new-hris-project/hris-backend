<?php

namespace App\Http\Controllers\Hris;

use App\Services\Hris\HrisTime;
use App\Services\Hris\PayrollRecap;
use App\Services\Hris\WageReport;
use Illuminate\Http\Request;

/**
 * The payroll reports per wage type under Payroll Management > Report (the user, 16-12-2026; layout of "Rekap Payroll.xlsx"):
 * Employee Movement (+ EM Recap), Fund Request (Permintaan Dana), Recap (Rekap) and Detail. They replace "Rekap & Detail
 * Upah / Non Upah": the Type (a wage type of Monthly Salary) is a choice of the report. Read only: posted payroll of the
 * employees in the data scope; one page at a time with the totals of the whole filter; every request is in the audit.
 */
class WageTypeReportController extends ReportController
{
    public const RECAP = '/rpt_wage_recap';

    public const FUND = '/rpt_fund_request';

    public const MOVEMENT = '/rpt_employee_movement';

    /** the old menus: a user with their right keeps the reports */
    private const OLD = ['/rpt_upah', '/rpt_nonupah'];

    /** Employee Movement by default: Basic Salary and the Biaya Lokasi group (I08 + I92 - D97) */
    public const MOVEMENT_DEFAULT = ['i:I01', 'g:I08'];

    private const CODES = ['nullable', 'string', 'max:3000', 'regex:/^[A-Za-z0-9 ._:\-,]*$/'];

    private function may(Request $request, string $menu): void
    {
        $this->allow($request, $menu, array_values(array_unique([...$this->schema->menus($menu)['open'], ...self::OLD])));
    }

    private static function list(?string $v): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) $v)), fn ($x) => $x !== ''));
    }

    /** the posted Salary months of the employees in the scope, the latest first */
    private function periods(object $me): array
    {
        return $this->db()->table('payroll_results as r')->join('payroll_runs as p', 'p.id', '=', 'r.run_id')->where('p.type', 'Salary')->where('r.status', 'Posted')
            ->whereIn('r.employee_id', $this->scope->employees($me)->select('employees.id'))->distinct()->orderByDesc('p.period')->pluck('p.period')->all();
    }

    /** the records of a month that the user may see */
    private function records(PayrollRecap $R, string $period, array $visible): array
    {
        $all = $R->month($period, function () use ($period) {
            $runs = $this->db()->table('payroll_runs')->where('type', 'Salary')->where('period', $period)->get()->keyBy('id');
            $names = [];
            foreach (array_unique(self::NAMES) as $collection) {
                $names[$collection] = $this->db()->table('master_records')->where('collection', $collection)->pluck('name', 'record_key')->all();
            }
            $items = $this->db()->table('master_records')->where('collection', '/komponen_gaji')->pluck('name', 'record_key')->all();
            $out = [];
            $this->db()->table('payroll_results as r')->join('employees as e', 'e.id', '=', 'r.employee_id')->whereIn('r.run_id', $runs->keys())->where('r.status', 'Posted')
                ->orderBy('r.id')->select(['r.*', 'e.employee_no', 'e.full_name', 'e.company_code as e_company', 'e.payroll_location_code as e_location',
                    'e.job_level_code as e_level', 'e.join_date as e_join', 'e.resign_date as e_resign'])
                ->chunk(500, function ($rows) use (&$out, $runs, $names, $items) {
                    foreach ($rows as $r) {
                        $out[] = $this->salary($runs[$r->run_id], $r, $names, $items) + ['emp' => (int) $r->employee_id, 'e' => ['company_code' => $r->e_company,
                            'payroll_location_code' => $r->e_location, 'job_level_code' => $r->e_level, 'join_date' => (string) $r->e_join, 'resign_date' => (string) $r->e_resign]];
                    }
                });

            return $out;
        });

        return array_values(array_filter($all, fn ($r) => isset($visible[$r['emp']])));
    }

    private function visible(object $me): array
    {
        return $this->scope->employees($me)->pluck('employees.id', 'employees.id')->all();
    }

    private function filters(array $v): array
    {
        return ['grp' => self::list($v['grp'] ?? ''), 'reg' => self::list($v['reg'] ?? ''), 'co' => self::list($v['co'] ?? ''), 'loc' => self::list($v['loc'] ?? '')];
    }

    private function common(): array
    {
        return ['period' => ['nullable', 'regex:/^(19|20)\d{2}-(0[1-9]|1[0-2])$/'], 'grp' => self::CODES, 'reg' => self::CODES, 'co' => self::CODES, 'loc' => self::CODES,
            'q' => ['nullable', 'string', 'max:100'], 'page' => ['nullable', 'integer', 'min:1'], 'size' => ['nullable', 'integer', 'min:1', 'max:5000'],
            'export' => ['nullable', 'in:1'], 'meta' => ['nullable', 'in:1']];
    }

    private function size(array $v): int
    {
        $size = (int) ($v['size'] ?? 25);
        if (! isset($v['export']) && ! in_array($size, [25, 50, 100], true)) {
            throw new HrisStop(422, 'SIZE', 'Show 25, 50 or 100 rows.');
        }

        return $size;
    }

    /** one page of a list */
    private static function page(array $list, int $size, int $page): array
    {
        $total = count($list);
        $pages = max(1, (int) ceil($total / $size));
        $page = min($page, $pages);

        return ['total' => $total, 'page' => $page, 'size' => $size, 'pages' => $pages, 'rows' => array_slice($list, ($page - 1) * $size, $size)];
    }

    /**
     * GET reports/wage-type?menu=/rpt_wage_recap|/rpt_fund_request&tab=rekap|detail&period&type&grp&reg&co&loc&q&page&size
     * Payroll Recap & Detail (one menu, two tabs; the user, 16-12-2026): columns = Salary Item Groups of the type; Fund Request: HC / INC / THP per company, last month and this month.
     */
    public function recap(Request $request)
    {
        $v = $request->validate(['menu' => ['required', 'in:'.self::RECAP.','.self::FUND], 'type' => ['nullable', 'string', 'max:50'], 'tab' => ['nullable', 'in:rekap,detail'],
            'qby' => ['nullable', 'in:rekap,detail'], 'sort' => ['nullable', 'in:group,nik,nama,thp'], 'dir' => ['nullable', 'in:asc,desc']] + $this->common());
        $this->may($request, $v['menu']);
        $me = $this->user($request);
        $R = app(PayrollRecap::class);
        $periods = $this->periods($me);
        $period = $v['period'] ?? ($periods[0] ?? substr(HrisTime::today(), 0, 7));
        $types = $R->types->monthly();
        $type = $v['type'] ?? ($types[0]['kode'] ?? '');
        if (! in_array($type, array_column($types, 'kode'), true)) {
            throw new HrisStop(422, 'TYPE', 'Choose a Type of the Monthly Salary.');
        }
        if (isset($v['meta'])) {
            return $this->ok(['periods' => $periods, 'period' => $period, 'types' => $types] + $R->lists());
        }
        $f = $this->filters($v);
        $visible = $this->visible($me);
        $bi = $R->filter($this->records($R, $period, $visible), $f);
        $base = ['periods' => $periods, 'period' => $period, 'type' => $type, 'types' => $types, 'filter' => $f];
        if ($v['menu'] === self::FUND) {
            $last = PayrollRecap::previous($period);
            $out = $base + ['last' => $last] + $R->fund($type, $R->filter($this->records($R, $last, $visible), $f), $bi);
            $record = $period.' '.$type;
        } else {
            $tab = $v['tab'] ?? 'rekap';
            $D = $R->columns($type, $bi);
            $L = $R->rows($D, $tab, (string) ($v['q'] ?? ''), $v['sort'] ?? 'group', ($v['dir'] ?? 'asc') === 'desc', $v['qby'] ?? null);
            $out = $base + ['tab' => $tab, 'inc' => $D['inc'], 'ded' => $D['ded'], 'employees' => count($D['all']), 'matched' => $L['matched'], 'untyped' => $D['untyped'],
                'totals' => $L['totals']] + self::page($L['rows'], $this->size($v), (int) ($v['page'] ?? 1));
            $record = $period.' '.$type.' '.$tab.' page '.$out['page'].' of '.$out['pages'];
        }
        $this->audit($me, $v, $record.self::filterText($f), $out);

        return $this->packed($request, $this->ok($out));
    }

    private static function filterText(array $f): string
    {
        $t = '';
        foreach (['grp' => 'group', 'reg' => 'region', 'co' => 'company', 'loc' => 'location'] as $k => $l) {
            if ($f[$k]) {
                $t .= ', '.$l.' '.implode('+', $f[$k]);
            }
        }

        return $t;
    }

    private function audit(object $me, array $v, string $record, array $out): void
    {
        $export = isset($v['export']);
        $this->atomic(fn () => $this->audit->add(['action' => $export ? 'Export' : 'Report', 'route' => $v['menu'],
            'record' => mb_substr($record.($export && isset($out['rows']) ? ', '.count($out['rows']).' row(s)' : ''), 0, 250)], $me));
    }

    /**
     * GET reports/employee-movement?period&items=i:I01,g:I08&grp&reg&co&loc&tab=detail|recap&q&page&size
     * Employee Movement: the employees whose amounts differ from last month, per company, with the check that their
     * differences make the change of the company; EM Recap: per company and Action how many employees and how much.
     */
    public function movement(Request $request)
    {
        $v = $request->validate(['items' => self::CODES, 'tab' => ['nullable', 'in:detail,recap']] + $this->common());
        $v['menu'] = self::MOVEMENT;
        $this->may($request, self::MOVEMENT);
        $me = $this->user($request);
        $R = app(PayrollRecap::class);
        $periods = $this->periods($me);
        $period = $v['period'] ?? ($periods[0] ?? substr(HrisTime::today(), 0, 7));
        if (isset($v['meta'])) {
            return $this->ok(['periods' => $periods, 'period' => $period, 'default_items' => self::MOVEMENT_DEFAULT] + $R->lists());
        }
        $cols = $R->movementColumns(self::list($v['items'] ?? '') ?: self::MOVEMENT_DEFAULT);
        if (! $cols) {
            throw new HrisStop(422, 'ITEMS', 'Choose at least one salary item or item group.');
        }
        $f = $this->filters($v);
        $visible = $this->visible($me);
        $last = PayrollRecap::previous($period);
        $bl = $R->filter($this->records($R, $last, $visible), $f);
        $bi = $R->filter($this->records($R, $period, $visible), $f);
        $emps = array_values(array_unique(array_merge(array_column($bl, 'emp'), array_column($bi, 'emp'))));
        $codes = array_merge(...array_column($cols, 'codes'));
        $M = $R->movement($cols, $bl, $bi, $this->actions($emps, $last, $period, $codes), $last.'-01', date('Y-m-t', strtotime($period.'-01')));
        $head = ['periods' => $periods, 'period' => $period, 'last' => $last, 'filter' => $f, 'columns' => array_map(fn ($c) => ['key' => $c['key'], 'label' => $c['label']], $cols),
            'total' => $M['total']];
        $tab = $v['tab'] ?? 'detail';
        if ($tab === 'recap') {
            $out = $head + ['tab' => 'recap', 'companies' => PayrollRecap::movementRecap($M, count($cols))];
            $this->audit($me, $v, $period.' EM Recap'.self::filterText($f), $out);

            return $this->ok($out);
        }
        $q = mb_strtolower(trim((string) ($v['q'] ?? '')));
        $list = [];
        $n = 0;
        foreach ($M['companies'] as $ci => $c) {
            $rows = $q === '' ? $c['rows'] : array_values(array_filter($c['rows'], fn ($r) => str_contains(mb_strtolower($r['nik'].' '.$r['nama']), $q)));
            $sum = ['co' => $c['co'], 'coName' => $c['coName'], 'bl' => $c['bl'], 'bi' => $c['bi'], 'change' => $c['change'], 'rowsDiff' => $c['rowsDiff'], 'rowsOld' => $c['rowsOld'], 'rowsNew' => $c['rowsNew'], 'rest' => $c['rest'], 'n' => count($c['rows'])];
            if (! $rows) {
                // a company without a moved employee still shows its totals (a row of its own)
                if ($q === '') {
                    $list[] = ['co' => $c['co'], 'coName' => $c['coName'], 'ci' => $ci + 1, 'empty' => true, 'newC' => true, 'subC' => $sum];
                }

                continue;
            }
            foreach ($rows as $i => $r) {
                unset($r['emp']);
                $list[] = $r + ['co' => $c['co'], 'coName' => $c['coName'], 'ci' => $ci + 1, 'i' => ++$n, 'newC' => $i === 0, 'subC' => $i === count($rows) - 1 ? $sum : null];
            }
        }
        $out = $head + ['tab' => 'detail', 'employees' => array_sum(array_map(fn ($c) => count($c['rows']), $M['companies']))] + self::page($list, $this->size($v), (int) ($v['page'] ?? 1));
        $this->audit($me, $v, $period.' page '.$out['page'].' of '.$out['pages'].self::filterText($f), $out);

        return $this->packed($request, $this->ok($out));
    }

    /**
     * The Action of the employees: posted transactions with the effective date in last month or this month (New Hire, the
     * PCN type, Termination, Salary Change, and Salary by Schedule of a chosen item), oldest first.
     *
     * @return array<int, array<int, array{date:string, action:string, note:string}>>
     */
    private function actions(array $emps, string $last, string $period, array $codes): array
    {
        if (! $emps) {
            return [];
        }
        $pcn = [];
        foreach ($this->db()->table('master_records')->where('collection', '/pcn_type')->where('status', '!=', 'Deleted')->get(['record_key', 'name', 'data']) as $p) {
            $name = (string) ((json_decode((string) $p->data, true) ?: [])['nama'] ?? $p->name ?? $p->record_key);
            $pcn[mb_strtolower((string) $p->record_key)] = $name;
            $pcn[mb_strtolower($name)] ??= $name;
        }
        $reasons = $this->db()->table('master_records')->where('collection', '/__terminasi')->pluck('name', 'record_key')->all();
        $out = [];
        foreach (array_chunk($emps, 2000) as $part) {
            $this->db()->table('transactions')->whereIn('employee_id', $part)->where('status', 'Posted')
                ->whereIn('type', ['/new_employee', '/employee_movement', '/employee_termination', '/trn_personal_salary', '/salary_by_schedule'])
                ->whereBetween('effective_date', [$last.'-01', date('Y-m-t', strtotime($period.'-01'))])->orderBy('effective_date')->orderBy('id')
                ->get(['employee_id', 'type', 'effective_date', 'reason_code', 'data'])->each(function ($t) use (&$out, $pcn, $reasons, $codes) {
                    $d = json_decode((string) $t->data, true) ?: [];
                    $date = (string) $t->effective_date;
                    [$action, $note] = match ($t->type) {
                        '/new_employee' => ['New Hire', ''],
                        '/employee_movement' => [$pcn[mb_strtolower(trim((string) ($d['tipe_pcn'] ?? '')))] ?? (trim((string) ($d['tipe_pcn'] ?? '')) ?: 'PCN'), ''],
                        '/employee_termination' => ['Termination', (string) ($t->reason_code ? 'Reason: '.($reasons[$t->reason_code] ?? $t->reason_code) : '')],
                        '/trn_personal_salary' => ['Salary Change', ''],
                        '/salary_by_schedule' => in_array((string) ($d['kode_komponen_gaji'] ?? ''), $codes, true) ? ['Salary by Schedule', 'Item '.$d['kode_komponen_gaji']] : [null, ''],
                    };
                    if ($action !== null) {
                        $out[(int) $t->employee_id][] = ['date' => $date, 'action' => $action, 'note' => $note];
                    }
                });
        }

        return $out;
    }
}
