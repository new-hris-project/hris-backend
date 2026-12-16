<?php

namespace App\Services\Hris;

use Illuminate\Support\Facades\DB;

/**
 * The payroll reports per wage type (the user, 16-12-2026; layout of "Rekap Payroll.xlsx", tools/rekap-payroll-study.md):
 * Employee Movement (+ EM Recap), Fund Request (Permintaan Dana), Recap (Rekap) and Detail, each for a Type of Monthly Salary
 * (WageTypes). The amounts are those of the posted payroll of the month, read item by item as the Rekap & Detail Upah report
 * reads them (WageReport::lines). A column is a Salary Item Group (/group_komponen_gaji, in its Report Order); an item without
 * a group is its own column.
 *
 * A month is decrypted once per state of its results and kept sealed (SalaryVault) in storage/app/insight, as Compare with
 * Last Month does: decrypting 3,000+ results takes seconds.
 */
class PayrollRecap
{
    public WageReport $wage;

    /** @var array<string, array{nama:string, order:float, on:bool}> */
    private array $groups = [];

    /** @var array<string, array{nama:string, iod:string, grp:string, on:bool}> */
    private array $items = [];

    /** @var array<string, string> business group code => name, in the order of the master */
    private array $business = [];

    /** @var array<string, string> region (location group) code => name, in the order of the master */
    private array $regions = [];

    /** @var array<string, string> item => wage type */
    private array $typeOf = [];

    public function __construct(public WageTypes $types, private SalaryVault $vault)
    {
        $this->wage = new WageReport();
        $rows = DB::connection('hris')->table('master_records')->whereIn('collection', ['/group_komponen_gaji', '/komponen_gaji', '/group_bisnis', '/lokasi_group'])
            ->where('status', '!=', 'Deleted')->orderBy('id')->get(['collection', 'record_key', 'name', 'status', 'data']);
        foreach ($rows as $r) {
            $d = json_decode((string) $r->data, true) ?: [];
            $k = (string) $r->record_key;
            $name = (string) ($d['nama'] ?? $r->name ?? $k);
            $on = $r->status !== 'Inactive' && ($d['aktif'] ?? '') !== 'Inactive' && ($d['status'] ?? '') !== 'Inactive';
            match ($r->collection) {
                '/group_komponen_gaji' => $this->groups[$k] ??= ['nama' => $name, 'order' => is_numeric($d['rpt_order'] ?? null) ? (float) $d['rpt_order'] : INF, 'on' => $on],
                '/komponen_gaji' => $this->items[$k] ??= ['nama' => $name, 'iod' => (string) ($d['iod'] ?? ''), 'grp' => (string) ($d['kode_grup_komponen_gaji'] ?? ''), 'on' => $on],
                '/group_bisnis' => $on ? $this->business[$k] ??= $name : null,
                '/lokasi_group' => $on ? $this->regions[$k] ??= $name : null,
            };
        }
    }

    public static function previous(string $period): string
    {
        return date('Y-m', strtotime($period.'-01 -1 month'));
    }

    /** the wage type of an item, asked once */
    public function typeOf(string $item): string
    {
        return $this->typeOf[$item] ??= $this->types->of($item);
    }

    /** the filters of the screens: business groups, regions, companies, payroll locations, item groups and items */
    public function lists(): array
    {
        $co = [];
        foreach ($this->wage->master('companies') as $k => $c) {
            $co[] = ['kode' => (string) $k, 'nama' => $c['nama'], 'grp' => $c['grp']];
        }
        $loc = [];
        foreach ($this->wage->master('locations') as $k => $l) {
            $loc[] = ['kode' => (string) $k, 'nama' => $l['nama'], 'reg' => $l['reg']];
        }
        usort($co, fn ($a, $b) => WageReport::text($a['kode'], $b['kode']));
        usort($loc, fn ($a, $b) => WageReport::text($a['kode'], $b['kode']));
        $groups = [];
        foreach ($this->orderedGroups() as $g) {
            $groups[] = ['kode' => $g, 'nama' => $this->groups[$g]['nama']];
        }
        $items = [];
        foreach ($this->items as $k => $i) {
            if ($i['on']) {
                $items[] = ['kode' => (string) $k, 'nama' => $i['nama'], 'grp' => $i['grp'], 'type' => $this->typeOf((string) $k)];
            }
        }
        usort($items, fn ($a, $b) => WageReport::natural($a['kode'], $b['kode']));
        $kv = fn (array $m) => array_map(fn ($k, $v) => ['kode' => (string) $k, 'nama' => $v], array_keys($m), $m);

        return ['business' => $kv($this->business), 'regions' => $kv($this->regions), 'companies' => $co, 'locations' => $loc, 'item_groups' => $groups, 'items' => $items];
    }

    /** the active item groups in their Report Order (then by code) */
    private function orderedGroups(): array
    {
        $g = array_keys(array_filter($this->groups, fn ($x) => $x['on']));
        usort($g, fn ($a, $b) => ($this->groups[$a]['order'] <=> $this->groups[$b]['order']) ?: WageReport::natural((string) $a, (string) $b));

        return array_map('strval', $g);
    }

    /**
     * The posted results of a month, one record per result: employee, company, payroll location, job level, join and end date,
     * income lines i[code] and deduction lines d[code] (WageReport::lines).
     *
     * @param  callable(): array  $rows  the report rows of the month (ReportController::salary + 'e' + 'emp'), read only when the month is not kept yet
     */
    public function month(string $period, callable $rows): array
    {
        $db = DB::connection('hris');
        $runs = $db->table('payroll_runs')->where('type', 'Salary')->where('period', $period)->orderBy('id')->get(['id', 'version', 'status']);
        if ($runs->isEmpty()) {
            return [];
        }
        $f = $db->table('payroll_results')->whereIn('run_id', $runs->pluck('id'))->where('status', 'Posted')
            ->selectRaw('COUNT(*) n, MAX(id) id, MAX(updated_at) u, MAX(created_at) c, SUM(version) v')->first();
        $m = $db->table('master_records')->whereIn('collection', ['/komponen_gaji', '/bpjs_tk', '/lokasi', '/perusahaan'])->selectRaw('COUNT(*) n, MAX(updated_at) u, MAX(id) id')->first();
        $mark = sha1(json_encode([$period, $runs, $f, $m, $db->table('employees')->max('updated_at'), 2]));
        $dir = storage_path('app/insight');
        $file = $dir.'/recap-'.$db->getDatabaseName().'-'.$period.'-'.$mark.'.bin';
        $purpose = 'payroll_recap.month|'.$period;
        try {
            if (is_file($file) && ($json = $this->vault->open($purpose, (string) file_get_contents($file))) !== null) {
                return json_decode($json, true, 64, JSON_THROW_ON_ERROR);
            }
        } catch (\Throwable) {
            // a file that cannot be opened is made again
        }
        $out = array_map(fn ($x) => $this->record($x), $rows());
        if (! is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        foreach (glob($dir.'/recap-'.$db->getDatabaseName().'-'.$period.'-*.bin') ?: [] as $old) {
            @unlink($old);
        }
        @file_put_contents($file, $this->vault->seal($purpose, json_encode($out, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)), LOCK_EX);

        return $out;
    }

    /** one report row of the month as a record (the fields as ReportController::wage reads them) */
    public function record(array $x): array
    {
        [$inc, $ded] = $this->wage->lines($x);
        $sum = function (array $L) {
            $o = [];
            foreach ($L as [$code, $amt]) {
                if ((float) $amt != 0) {
                    $o[$code] = round(($o[$code] ?? 0) + (float) $amt, 2);
                }
            }

            return $o;
        };
        $e = $x['e'] ?? [];
        $pick = fn (string $f, string $today) => ($x[$f] ?? '') !== '' && $x[$f] !== null ? (string) $x[$f] : (string) ($e[$today] ?? '');
        $loc = $pick('kode_lokasi_payroll', 'payroll_location_code');

        return ['emp' => (int) ($x['emp'] ?? 0), 'nik' => (string) ($x['nik'] ?? ''), 'nama' => (string) ($x['nama'] ?? ''), 'co' => $pick('kode_perusahaan', 'company_code'),
            'loc' => $loc, 'locName' => (string) (($x['nama_lokasi_payroll'] ?? '') !== '' ? $x['nama_lokasi_payroll'] : ($this->wage->master('locations')[$loc]['nama'] ?? '')),
            'lvl' => $pick('kode_tingkat_jabatan', 'job_level_code'), 'join' => $pick('tanggal_bergabung', 'join_date'), 'end' => $pick('tanggal_resign', 'resign_date'),
            'i' => $sum($inc), 'd' => $sum($ded)];
    }

    /**
     * The records in the filter: business groups of the company, regions of the payroll location ('-' = no region),
     * companies and payroll locations; an empty list is all.
     */
    public function filter(array $recs, array $f): array
    {
        $co = $this->wage->master('companies');
        $loc = $this->wage->master('locations');

        return array_values(array_filter($recs, function ($r) use ($f, $co, $loc) {
            $reg = (string) ($loc[$r['loc']]['reg'] ?? '');

            return (! $f['grp'] || in_array((string) ($co[$r['co']]['grp'] ?? ''), $f['grp'], true))
                && (! $f['reg'] || in_array($reg === '' ? '-' : $reg, $f['reg'], true))
                && (! $f['co'] || in_array($r['co'], $f['co'], true)) && (! $f['loc'] || in_array($r['loc'], $f['loc'], true));
        }));
    }

    /** the column of an item: its group, else the item itself */
    private function columnOf(string $code): string
    {
        $g = $this->items[$code]['grp'] ?? '';

        return $g !== '' && isset($this->groups[$g]) ? $g : 'i:'.$code;
    }

    private function label(string $key): string
    {
        return str_starts_with($key, 'i:') ? substr($key, 2).' - '.($this->items[substr($key, 2)]['nama'] ?? '') : $key.' - '.($this->groups[$key]['nama'] ?? '');
    }

    /**
     * The report of a wage type in the form of WageReport::build: the income and deduction columns and the records with an
     * amount of the type (v = amount per column, ti income, td deductions, thp). A column of deduction items only is a
     * deduction column; a deduction item in an income column lowers it (I08 group = I08 + I92 - D97). Every active group
     * of the type is a column, in the Report Order; other columns only when they have an amount.
     */
    public function columns(string $type, array $recs): array
    {
        $cols = [];
        foreach ($this->items as $code => $it) {
            if ($this->typeOf((string) $code) !== $type) {
                continue;
            }
            $k = $this->columnOf((string) $code);
            $c = $cols[$k] ??= ['ded' => true, 'on' => false];
            $c['ded'] = $c['ded'] && $it['iod'] === 'Deduction';
            $c['on'] = $c['on'] || ($it['on'] && (str_starts_with($k, 'i:') ? false : $this->groups[$k]['on']));
            $cols[$k] = $c;
        }
        $all = [];
        $untyped = 0;
        $has = [];
        foreach ($recs as $r) {
            $v = [];
            $other = false;
            foreach ([[$r['i'], 1], [$r['d'], -1]] as [$L, $side]) {
                foreach ($L as $code => $amt) {
                    $t = $this->typeOf((string) $code);
                    if ($t !== $type) {
                        $other = $other || $t === '';

                        continue;
                    }
                    $k = $this->columnOf((string) $code);
                    $cols[$k] ??= ['ded' => $side < 0, 'on' => false];
                    $v[$k] =($v[$k] ?? 0) + ($cols[$k]['ded'] ? -$side : $side) * (float) $amt;
                }
            }
            $untyped += $other ? 1 : 0;
            $v = array_filter(array_map(fn ($a) => round($a, 2), $v), fn ($a) => $a != 0);
            if (! $v) {
                continue;
            }
            foreach ($v as $k => $a) {
                $has[$k] = true;
            }
            $ti = $td = 0.0;
            foreach ($v as $k => $a) {
                $cols[$k]['ded'] ? $td += $a : $ti += $a;
            }
            $all[] = ['x' => ['nik' => $r['nik'], 'nama' => $r['nama']], 'emp' => $r['emp'], 'co' => $r['co'], 'loc' => $r['loc'], 'locName' => $r['locName'], 'lvl' => $r['lvl'],
                'join' => $r['join'], 'end' => $r['end'], 'v' => $v, 'ti' => round($ti, 2), 'td' => round($td, 2), 'thp' => round($ti - $td, 2)];
        }
        $rank = array_flip($this->orderedGroups());
        $keys = array_keys(array_filter($cols, fn ($c, $k) => $c['on'] || isset($has[$k]), ARRAY_FILTER_USE_BOTH));
        usort($keys, function ($a, $b) use ($rank) {
            $ia = str_starts_with($a, 'i:') ? 1 : 0;
            $ib = str_starts_with($b, 'i:') ? 1 : 0;

            return ($ia <=> $ib) ?: (($rank[$a] ?? INF) <=> ($rank[$b] ?? INF)) ?: WageReport::natural($a, $b);
        });
        $inc = $ded = [];
        foreach ($keys as $k) {
            $cols[$k]['ded'] ? $ded[] = [$k, $this->label($k)] : $inc[] = [$k, $this->label($k)];
        }

        return ['inc' => $inc, 'ded' => $ded, 'all' => $all, 'untyped' => $untyped];
    }

    /**
     * Recap (one row per payroll location) or Detail (one row per employee) of the report: the rows in the order of the
     * groups with the group headers (newC/newL) and subtotals (subC/subL) on them, as ReportController::wage gives them.
     * The order (Employee ID, name, THP) works inside the groups, so the subtotals stay (WageReport::order, the user 16-12-2026).
     * $qby: the tab where the search was typed (Excel reads Recap and Detail of the same search); default the tab itself.
     */
    public function rows(array $D, string $tab, string $q, string $sort = 'group', bool $desc = false, ?string $qby = null): array
    {
        $A = $D['all'];
        $G0 = $this->wage->groups($A);
        $coName = [];
        foreach ($G0 as $g) {
            $coName[$g['co']] = $g['coName'];
        }
        $q = mb_strtolower(trim($q));
        if ($q !== '') {
            $A = array_values(array_filter($A, fn ($r) => str_contains(mb_strtolower(($qby ?? $tab) === 'detail' ? $r['x']['nik'].' '.$r['x']['nama']
                : $r['co'].' '.($coName[$r['co']] ?? '').' '.$r['loc'].' '.$r['locName']), $q)));
        }
        $line = fn (array $X) => WageReport::line($D, $X);
        $list = [];
        foreach (WageReport::order($this->wage->groups($A), $tab, $sort, $desc) as $ci => $c) {
            $all = array_merge(...array_map(fn ($l) => $l['emps'], $c['locs']));
            foreach ($c['locs'] as $li => $l) {
                $lastL = $li === count($c['locs']) - 1;
                if ($tab === 'rekap') {
                    $list[] = ['co' => $c['co'], 'coName' => $c['coName'], 'ci' => $ci + 1, 'li' => $li + 1, 'loc' => $l['loc'], 'locName' => $l['locName'], 'n' => count($l['emps']),
                        'line' => $line($l['emps']), 'newC' => $li === 0, 'subC' => $lastL ? $line($all) : null];

                    continue;
                }
                foreach ($l['emps'] as $i => $r) {
                    $endL = $i === count($l['emps']) - 1;
                    $list[] = ['co' => $c['co'], 'coName' => $c['coName'], 'ci' => $ci + 1, 'li' => $li + 1, 'i' => $i + 1, 'loc' => $l['loc'], 'locName' => $l['locName'],
                        'nik' => (string) $r['x']['nik'], 'nama' => (string) $r['x']['nama'], 'lvl' => $r['lvl'], 'join' => $r['join'], 'end' => $r['end'],
                        'line' => $line([$r]), 'newC' => $li === 0 && $i === 0, 'newL' => $i === 0, 'subL' => $endL ? $line($l['emps']) : null, 'subC' => $endL && $lastL ? $line($all) : null];
                }
            }
        }

        return ['rows' => $list, 'matched' => count($A), 'totals' => $line($A)];
    }

    /** section of a company row of the Fund Request: business group of the company and region of the payroll location */
    private function section(array $r): array
    {
        $grp = (string) ($this->wage->master('companies')[$r['co']]['grp'] ?? '');
        $reg = (string) ($this->wage->master('locations')[$r['loc']]['reg'] ?? '');

        return [$grp, $reg];
    }

    /**
     * Fund Request (Permintaan Dana): per business group and region (sections) per company HC (employees with income of the
     * type > 0), INC (income of the type) and THP of the type, last month (BL) and this month (BI) and the difference;
     * a total per section, per business group when it has more than one section, and Total All.
     */
    public function fund(string $type, array $bl, array $bi): array
    {
        $agg = [];
        foreach (['bl' => $this->columns($type, $bl)['all'], 'bi' => $this->columns($type, $bi)['all']] as $m => $A) {
            foreach ($A as $r) {
                [$g, $reg] = $this->section($r);
                $a = &$agg[$g][$reg][$r['co']];
                $a ??= ['bl' => ['hc' => [], 'inc' => 0.0, 'thp' => 0.0], 'bi' => ['hc' => [], 'inc' => 0.0, 'thp' => 0.0]];
                if ($r['ti'] > 0) {
                    $a[$m]['hc'][$r['emp']] = 1;
                }
                $a[$m]['inc'] += $r['ti'];
                $a[$m]['thp'] += $r['thp'];
                unset($a);
            }
        }
        $num = fn (array $x) => [count($x['hc']), round($x['inc'], 2) + 0, round($x['thp'], 2) + 0];
        $add = fn (array $a, array $b) => array_map(fn ($x, $y) => round($x + $y, 2) + 0, $a, $b);
        $zero = [0, 0, 0];
        $mk = fn (array $o, array $n) => ['bl' => $o, 'bi' => $n, 'd' => array_map(fn ($x, $y) => round($y - $x, 2) + 0, $o, $n)];
        $gOrder = array_flip(array_keys($this->business));
        $rOrder = array_flip(array_keys($this->regions));
        uksort($agg, fn ($a, $b) => (($gOrder[$a] ?? INF) <=> ($gOrder[$b] ?? INF)) ?: WageReport::text((string) $a, (string) $b));
        $rows = [];
        $all = [$zero, $zero];
        $coNames = $this->wage->master('companies');
        foreach ($agg as $g => $R) {
            uksort($R, fn ($a, $b) => (($rOrder[$a] ?? INF) <=> ($rOrder[$b] ?? INF)) ?: WageReport::text((string) $a, (string) $b));
            $gt = [$zero, $zero];
            foreach ($R as $reg => $C) {
                uksort($C, fn ($a, $b) => WageReport::text((string) $a, (string) $b));
                $label = trim(($g === '' ? '(no business group)' : $g).' '.($reg === '' ? '(no region)' : ($this->regions[$reg] ?? $reg)));
                $rows[] = ['kind' => 'sec', 'grp' => (string) $g, 'reg' => (string) $reg, 'label' => $label];
                $st = [$zero, $zero];
                $no = 0;
                foreach ($C as $co => $a) {
                    [$o, $n] = [$num($a['bl']), $num($a['bi'])];
                    $rows[] = ['kind' => 'co', 'no' => ++$no, 'co' => (string) $co, 'coName' => ($coNames[$co]['nama'] ?? '') ?: (string) $co] + $mk($o, $n);
                    $st = [$add($st[0], $o), $add($st[1], $n)];
                }
                $rows[] = ['kind' => 'tot', 'label' => 'Total '.$label] + $mk(...$st);
                $gt = [$add($gt[0], $st[0]), $add($gt[1], $st[1])];
            }
            if (count($R) > 1) {
                $rows[] = ['kind' => 'gtot', 'label' => 'Total '.($g === '' ? '(no business group)' : $g).' '.implode(' + ', array_map(fn ($r) => $r === '' ? '(no region)' : ($this->regions[$r] ?? $r), array_keys($R)))] + $mk(...$gt);
            }
            $all = [$add($all[0], $gt[0]), $add($all[1], $gt[1])];
        }

        return ['rows' => $rows, 'total' => ['kind' => 'all', 'label' => 'Total All'] + $mk(...$all)];
    }

    /**
     * The columns of Employee Movement: 'i:<item>' (one item) or 'g:<group>' (every item of the group; deductions lower it).
     *
     * @return array<int, array{key:string, label:string, codes:array<int,string>}>
     */
    public function movementColumns(array $keys): array
    {
        $out = [];
        foreach ($keys as $k) {
            if (str_starts_with($k, 'g:') && isset($this->groups[substr($k, 2)])) {
                $g = substr($k, 2);
                $out[] = ['key' => $k, 'label' => $this->groups[$g]['nama'], 'codes' => array_map('strval', array_keys(array_filter($this->items, fn ($i) => $i['grp'] === $g)))];
            } elseif (str_starts_with($k, 'i:') && isset($this->items[substr($k, 2)])) {
                $out[] = ['key' => $k, 'label' => $this->items[substr($k, 2)]['nama'], 'codes' => [substr($k, 2)]];
            }
        }

        return $out;
    }

    /**
     * Employee Movement: per company the employees whose amounts of the columns differ between last month (BL, Old) and this
     * month (BI, New), one row per employee and company (a transfer of company is a row in both companies), with the job,
     * company and payroll location of both months and the Action of the posted transactions. Per company the totals of all
     * its employees BL and BI, the change, the sum of the differences of the rows and the rest that the rows do not explain.
     *
     * @param  array<int, array<int, array{date:string, action:string, note:string}>>  $acts  employee => actions
     */
    public function movement(array $cols, array $bl, array $bi, array $acts, string $from = '', string $to = ''): array
    {
        $amt = function (array $r) use ($cols) {
            return array_map(function ($c) use ($r) {
                $s = 0.0;
                foreach ($c['codes'] as $code) {
                    $s += (float) ($r['i'][$code] ?? 0) - (float) ($r['d'][$code] ?? 0);
                }

                return $s;
            }, $cols);
        };
        $nc = count($cols);
        $zero = array_fill(0, $nc, 0.0);
        $add = fn (array $a, array $b) => array_map(fn ($x, $y) => $x + $y, $a, $b);
        $pairs = [];
        $who = [];
        $tot = [];
        foreach (['o' => $bl, 'n' => $bi] as $m => $R) {
            foreach ($R as $r) {
                $a = $amt($r);
                $p = &$pairs[$r['co']][$r['emp']];
                $p ??= ['o' => $zero, 'n' => $zero];
                $p[$m] = $add($p[$m], $a);
                unset($p);
                $who[$r['emp']][$m] ??= $r;
                if (($who[$r['emp']][$m]['co'] ?? '') !== $r['co'] && ! isset($who[$r['emp']][$m.$r['co']])) {
                    $who[$r['emp']][$m.$r['co']] = $r;
                }
                $t = &$tot[$r['co']];
                $t ??= ['o' => $zero, 'n' => $zero];
                $t[$m] = $add($t[$m], $a);
                unset($t);
            }
        }
        $coNames = $this->wage->master('companies');
        uksort($pairs, fn ($a, $b) => WageReport::text((string) $a, (string) $b));
        $r2 = fn (array $a) => array_map(fn ($x) => round($x, 2) + 0, $a);
        $companies = [];
        $grand = ['o' => $zero, 'n' => $zero, 'rows' => $zero];
        foreach ($pairs as $co => $P) {
            $rows = [];
            foreach ($P as $emp => $p) {
                $d = array_map(fn ($x, $y) => round($y - $x, 2), $p['o'], $p['n']);
                if (! array_filter($d, fn ($x) => abs($x) >= 0.005)) {
                    continue;
                }
                $o = $who[$emp]['o'.$co] ?? $who[$emp]['o'] ?? null;
                $n = $who[$emp]['n'.$co] ?? $who[$emp]['n'] ?? null;
                $base = $n ?? $o;
                $A = $acts[$emp] ?? [];
                $act = array_column($A, 'action');
                // a hire or leaver without its transaction (e.g. migrated): by the join or end date in the two months
                $in = fn (string $d) => $d !== '' && $from !== '' && $d >= $from && $d <= $to;
                if (! $o && $in((string) $n['join']) && ! in_array('New Hire', $act, true)) {
                    $act[] = 'New Hire';
                }
                if (! $n && $in((string) $o['end']) && ! in_array('Termination', $act, true)) {
                    $act[] = 'Termination';
                }
                $act = self::actionOrder($act);
                $note = array_values(array_filter(array_unique(array_column($A, 'note'))));
                if (! $o) {
                    $note[] = 'Not paid last month';
                } elseif (! $n) {
                    $note[] = 'Not paid this month';
                }
                $rows[] = ['emp' => (int) $emp, 'nik' => $base['nik'], 'nama' => $base['nama'], 'join' => $base['join'], 'eff' => $A[0]['date'] ?? '',
                    'lvl' => [$o['lvl'] ?? '', $n['lvl'] ?? ''], 'pt' => [$o['co'] ?? '', $n['co'] ?? ''], 'loc' => [$o['loc'] ?? '', $n['loc'] ?? ''],
                    'action' => implode(', ', $act), 'note' => implode('; ', $note), 'old' => $r2($p['o']), 'new' => $r2($p['n']), 'diff' => $r2($d)];
            }
            usort($rows, fn ($a, $b) => WageReport::text($a['nik'], $b['nik']));
            $sum = array_reduce($rows, fn ($s, $r) => $add($s, $r['diff']), $zero);
            $change = array_map(fn ($x, $y) => $y - $x, $tot[$co]['o'], $tot[$co]['n']);
            $companies[] = ['co' => (string) $co, 'coName' => ($coNames[$co]['nama'] ?? '') ?: (string) $co, 'rows' => $rows,
                'bl' => $r2($tot[$co]['o']), 'bi' => $r2($tot[$co]['n']), 'change' => $r2($change), 'rowsDiff' => $r2($sum), 'rowsOld' => $r2(array_reduce($rows, fn ($s, $r) => $add($s, $r['old']), $zero)), 'rowsNew' => $r2(array_reduce($rows, fn ($s, $r) => $add($s, $r['new']), $zero)),
                'rest' => $r2(array_map(fn ($x, $y) => $x - $y, $change, $sum))];
            $grand = ['o' => $add($grand['o'], $tot[$co]['o']), 'n' => $add($grand['n'], $tot[$co]['n']), 'rows' => $add($grand['rows'], $sum)];
        }
        $gc = array_map(fn ($x, $y) => $y - $x, $grand['o'], $grand['n']);

        return ['companies' => $companies, 'total' => ['bl' => $r2($grand['o']), 'bi' => $r2($grand['n']), 'change' => $r2($gc), 'rowsDiff' => $r2($grand['rows']),
            'rest' => $r2(array_map(fn ($x, $y) => $x - $y, $gc, $grand['rows']))]];
    }

    /** the actions once each: New Hire, Termination, the PCN types, Salary Change, Salary by Schedule */
    public static function actionOrder(array $act): array
    {
        $rank = fn (string $a) => ['New Hire' => 0, 'Termination' => 1, 'Salary Change' => 3, 'Salary by Schedule' => 4][$a] ?? 2;
        $act = array_values(array_unique($act));
        usort($act, fn ($a, $b) => ($rank($a) <=> $rank($b)) ?: strnatcasecmp($a, $b));

        return $act;
    }

    /** EM Recap: per company and Action the number of employees and the sum of their differences */
    public static function movementRecap(array $M, int $nc): array
    {
        $out = [];
        foreach ($M['companies'] as $c) {
            $by = [];
            foreach ($c['rows'] as $r) {
                $k = $r['action'] !== '' ? $r['action'] : '(no transaction)';
                $b = $by[$k] ?? ['n' => 0, 'diff' => array_fill(0, $nc, 0.0)];
                $b['n']++;
                $b['diff'] = array_map(fn ($x, $y) => round($x + $y, 2) + 0, $b['diff'], $r['diff']);
                $by[$k] = $b;
            }
            ksort($by, SORT_NATURAL | SORT_FLAG_CASE);
            $out[] = ['co' => $c['co'], 'coName' => $c['coName'], 'n' => count($c['rows']), 'actions' => array_map(fn ($k, $b) => ['action' => (string) $k] + $b, array_keys($by), $by),
                'bl' => $c['bl'], 'bi' => $c['bi'], 'change' => $c['change'], 'rowsDiff' => $c['rowsDiff'], 'rest' => $c['rest']];
        }

        return $out;
    }
}
