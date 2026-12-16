<?php

namespace App\Services\Hris;

use Illuminate\Support\Facades\DB;

/**
 * Rekap & Detail Upah / Non Upah on the server, one page at a time (the user, 15-12-2026: the screens loaded every
 * employee of the month into the browser and were slow). The numbers are those of the screens before (37-reports3.js
 * payLines / upVals / upData with 37k-uat2.js and 56-hris-new.js): the columns are the active salary components of the
 * type of the report with an amount in the month, the items of one category are one column, the BPJS TK lines come from
 * the first active BPJS TK template, and the rows are grouped per company and payroll location.
 *
 * rows() gets the report rows of the month as ReportController::salary() makes them (fields nik, nama, kode_* and calc).
 */
class WageReport
{
    /** Codes of names of components without a code (26-reports.js COMPCODE) */
    private const BY_NAME = ['Overtime' => 'I51', 'Lembur' => 'I51', 'Transport Allowance' => 'I26', 'Meal Allowance' => 'I27', 'Position Allowance' => 'I19',
        'Housing Allowance' => 'I54', 'Lembur Lumpsum' => 'I16', 'Communication Allowance' => 'I14', 'Shift Allowance' => 'I99', 'Incentive' => 'I30'];

    private array $items = [];

    private array $active = [];

    private array $cats = [];

    private array $companies = [];

    private array $locations = [];

    private array $levels = [];

    private array $levelByName = [];

    private array $tk = [];

    public function __construct()
    {
        $this->masters();
    }

    private function masters(): void
    {
        $rows = DB::connection('hris')->table('master_records')->whereIn('collection', ['/komponen_gaji', '/kategori_komponen_gaji', '/perusahaan', '/lokasi', '/tingkat_jabatan', '/bpjs_tk'])
            ->where('status', '!=', 'Deleted')->orderBy('id')->get(['collection', 'record_key', 'name', 'status', 'data']);
        foreach ($rows as $r) {
            $d = json_decode((string) $r->data, true) ?: [];
            $on = $r->status !== 'Inactive' && ($d['aktif'] ?? '') !== 'Inactive' && ($d['status'] ?? '') !== 'Inactive';
            $k = (string) $r->record_key;
            $name = (string) ($d['nama'] ?? $r->name ?? '');
            switch ($r->collection) {
                case '/komponen_gaji':
                    $this->items[$k] ??= ['kode' => $k, 'nama' => $name, 'iod' => (string) ($d['iod'] ?? ''), 'type' => self::kind((string) ($d['type'] ?? '')), 'cat' => (string) ($d['kode_kategori'] ?? '')];
                    if ($on) {
                        $this->active[] = $this->items[$k];
                    }
                    break;
                case '/kategori_komponen_gaji':
                    $this->cats[$k] ??= $name;
                    break;
                case '/perusahaan':
                    $this->companies[$k] ??= ['nama' => $name, 'grp' => (string) ($d['kode_grup_bisnis'] ?? '')];
                    break;
                case '/lokasi':
                    $this->locations[$k] ??= ['nama' => $name, 'reg' => (string) ($d['kode_lokasi_grup'] ?? '')];
                    break;
                case '/tingkat_jabatan':
                    $this->levels[$k] ??= (string) ($d['kode_jl_group'] ?? '');
                    $this->levelByName[$name] ??= (string) ($d['kode_jl_group'] ?? '');
                    break;
                case '/bpjs_tk':
                    if ($on && $this->tk === []) {
                        $this->tk = $d;
                    }
            }
        }
        if ($this->tk === []) {
            $this->tk = ['jht_p' => 3.7, 'jht_tk' => 2, 'jp_p' => 2, 'jp_tk' => 1, 'jkk' => .24, 'jk' => .3, 'maks_gaji_jp' => 10547400];
        }
    }

    /** the masters read once: items, companies [nama, grp], payroll locations [nama, reg] */
    public function master(string $which): array
    {
        return match ($which) {
            'items' => $this->items,
            'companies' => $this->companies,
            'locations' => $this->locations,
        };
    }

    /**
     * The column kind of a salary item in Rekap & Detail Upah / Non Upah: the code of its Wage Type (master /wage_type, the user
     * 16-12-2026) read as before the master: the main type and THR & Bonus types are Upah, every other type of the Monthly Salary
     * (Non Upah, IK) is Non Upah, so these two reports show the same numbers as before.
     */
    private static function kind(string $type): string
    {
        return $type === '' || \App\Services\Hris\Payroll\WageType::code($type) === null ? $type : (\App\Services\Hris\Payroll\WageType::isMainValue($type) ? 'Upah' : 'Non Upah');
    }

    /** The active report categories [{kode, nama, grp, reg, jlg}]. */
    public static function categories(): array
    {
        return DB::connection('hris')->table('master_records')->where('collection', '/report_category')->where('status', 'Active')->orderBy('id')->get(['record_key', 'name', 'data'])
            ->map(function ($r) {
                $d = json_decode((string) $r->data, true) ?: [];

                return ['kode' => (string) $r->record_key, 'nama' => (string) ($d['nama'] ?? $r->name ?? $r->record_key), 'grp' => (string) ($d['grp'] ?? ''), 'reg' => (string) ($d['reg'] ?? ''), 'jlg' => (string) ($d['jlg'] ?? '')];
            })->values()->all();
    }

    /**
     * The whole report of the month: columns, every employee row (in the order of the report) and the groups.
     *
     * @param  array<int, array>  $rows  report rows; e = the employee of today for empty fields of the month
     */
    public function build(array $rows, string $kind, ?array $cat): array
    {
        $out = [];
        foreach ($rows as $x) {
            if (! $this->inCat($cat, $x)) {
                continue;
            }
            $out[] = ['x' => $x, 'co' => $this->pick($x, 'kode_perusahaan', 'company_code'), 'loc' => $this->pick($x, 'kode_lokasi_payroll', 'payroll_location_code'),
                'locName' => (string) (($x['nama_lokasi_payroll'] ?? '') !== '' ? $x['nama_lokasi_payroll'] : ($this->locations[$x['e']['payroll_location_code'] ?? '']['nama'] ?? '')),
                'v' => $this->values($x, $kind)];
        }
        // the columns
        $K = array_values(array_filter($this->active, fn ($k) => $k['type'] === $kind));
        usort($K, fn ($a, $b) => $a['kode'] === 'I01' ? -1 : ($b['kode'] === 'I01' ? 1 : self::natural($a['kode'], $b['kode'])));
        $inc = $this->fold(array_values(array_filter($K, fn ($k) => $k['iod'] !== 'Deduction')));
        $ded = $kind === 'Upah' ? $this->fold(array_values(array_filter($K, fn ($k) => $k['iod'] === 'Deduction'))) : [];
        $any = fn (string $c) => array_reduce($out, fn ($s, $r) => $s || (float) ($r['v'][$c] ?? 0) != 0, false);
        if ($any('oi')) {
            $inc[] = ['oi', 'Others'];
        }
        if ($any('od')) {
            $ded[] = ['od', 'Others'];
        }
        $inc = array_values(array_filter($inc, fn ($c) => $any($c[0])));
        $ded = array_values(array_filter($ded, fn ($c) => $any($c[0])));
        if (! $inc && $out) {
            $inc = [['I01', 'I01 - '.($this->items['I01']['nama'] ?? 'Basic Salary')]];
        }
        foreach ($out as &$r) {
            $r['ti'] = array_reduce($inc, fn ($s, $c) => $s + (float) ($r['v'][$c[0]] ?? 0), 0.0);
            $r['td'] = array_reduce($ded, fn ($s, $c) => $s + (float) ($r['v'][$c[0]] ?? 0), 0.0);
            $r['thp'] = $r['ti'] - $r['td'];
        }
        unset($r);

        return ['inc' => $inc, 'ded' => $ded, 'all' => $out];
    }

    /** The line of amounts of some rows: the income columns, their total, the deduction columns and their total, THP. */
    public static function line(array $D, array $A): array
    {
        $sum = fn ($k) => array_reduce($A, fn ($s, $r) => $s + (in_array($k, ['ti', 'td', 'thp'], true) ? $r[$k] : (float) ($r['v'][$k] ?? 0)), 0.0);
        $out = array_map(fn ($c) => $sum($c[0]), $D['inc']);
        $out[] = $sum('ti');
        if ($D['ded']) {
            foreach ($D['ded'] as $c) {
                $out[] = $sum($c[0]);
            }
            $out[] = $sum('td');
        }
        $out[] = $sum('thp');

        return array_map(fn ($v) => round($v, 2) + 0, $out);
    }

    /**
     * Companies → payroll locations → employees, in the order of the screens before (codes ascending, employees by ID).
     *
     * @return array<int, array{co:string, coName:string, locs:array}>
     */
    public function groups(array $A): array
    {
        $by = function (array $A, callable $key) {
            $m = [];
            foreach ($A as $a) {
                $m[$key($a)][] = $a;
            }
            uksort($m, fn ($a, $b) => self::text((string) $a, (string) $b));

            return $m;
        };
        $out = [];
        foreach ($by($A, fn ($r) => $r['co']) as $co => $B) {
            $locs = [];
            foreach ($by($B, fn ($r) => $r['loc']) as $loc => $C) {
                usort($C, fn ($a, $b) => self::text((string) $a['x']['nik'], (string) $b['x']['nik']));
                $locs[] = ['loc' => (string) $loc, 'locName' => $C[0]['locName'], 'emps' => $C];
            }
            $out[] = ['co' => (string) $co, 'coName' => ($this->companies[$co]['nama'] ?? '') !== '' ? $this->companies[$co]['nama'] : (string) $co, 'locs' => $locs];
        }

        return $out;
    }

    /**
     * The order of the screen inside the groups (the user, 16-12-2026: the subtotals per company and payroll location stay
     * when the user sorts by Employee ID, name or THP). Detail: the employees of every location in that order. Rekap: the
     * locations of every company by code (nik), name (nama) or THP. The companies stay in the order of their codes; only
     * the order "group" descending turns the companies and the locations around as well.
     *
     * @param  array<int, array{co:string, coName:string, locs:array}>  $G  from groups()
     */
    public static function order(array $G, string $tab, string $sort, bool $desc): array
    {
        $dir = $desc ? -1 : 1;
        $thp = fn (array $emps) => array_sum(array_column($emps, 'thp'));
        $emp = fn ($a, $b) => match ($sort) {
            'nama' => self::text((string) $a['x']['nama'], (string) $b['x']['nama']),
            'thp' => $a['thp'] <=> $b['thp'],
            default => 0,
        } * $dir ?: self::text((string) $a['x']['nik'], (string) $b['x']['nik']) * ($sort === 'nik' || $sort === 'group' ? $dir : 1);
        $loc = fn ($a, $b) => $tab === 'rekap' ? (match ($sort) {
            'nama' => self::text((string) $a['locName'], (string) $b['locName']),
            'thp' => $thp($a['emps']) <=> $thp($b['emps']),
            default => 0,
        } * $dir ?: self::text($a['loc'], $b['loc']) * ($sort === 'nik' || $sort === 'group' ? $dir : 1))
            : self::text($a['loc'], $b['loc']) * ($sort === 'group' ? $dir : 1);
        foreach ($G as &$c) {
            foreach ($c['locs'] as &$l) {
                usort($l['emps'], $emp);
            }
            unset($l);
            usort($c['locs'], $loc);
        }
        unset($c);
        if ($sort === 'group' && $desc) {
            $G = array_reverse($G);
        }

        return $G;
    }

    /** a field of the month, else of the employee today (121-hris-pay-attr.js payEmp) */
    private function pick(array $x, string $field, string $today): string
    {
        $v = $x[$field] ?? null;

        return $v !== null && $v !== '' ? (string) $v : (string) ($x['e'][$today] ?? '');
    }

    /** 37-reports3.js inCat: business group of the company, region of the payroll location, job level group */
    private function inCat(?array $cat, array $x): bool
    {
        if (! $cat) {
            return true;
        }
        if ($cat['grp'] !== '' && ($this->companies[$this->pick($x, 'kode_perusahaan', 'company_code')]['grp'] ?? null) !== $cat['grp']) {
            return false;
        }
        if ($cat['reg'] !== '' && ($this->locations[$this->pick($x, 'kode_lokasi_payroll', 'payroll_location_code')]['reg'] ?? '') !== $cat['reg']) {
            return false;
        }
        if ($cat['jlg'] !== '') {
            $code = $this->pick($x, 'kode_tingkat_jabatan', 'job_level_code');
            $jl = array_key_exists($code, $this->levels) ? $this->levels[$code] : ($this->levelByName[(string) ($x['tingkat_jabatan'] ?? '')] ?? null);
            if ($jl !== $cat['jlg']) {
                return false;
            }
        }

        return true;
    }

    /** the items of one category become one column, named after the category, at the place of its first item */
    private function fold(array $K): array
    {
        $out = [];
        $seen = [];
        foreach ($K as $k) {
            if ($k['cat'] === '') {
                $out[] = [$k['kode'], $k['kode'].' - '.$k['nama']];
            } elseif (! isset($seen[$k['cat']])) {
                $seen[$k['cat']] = 1;
                $out[] = ['cat:'.$k['cat'], $this->cats[$k['cat']] ?? $k['cat']];
            }
        }

        return $out;
    }

    private static function jsRound(float $v): float
    {
        return floor($v + 0.5);
    }

    /**
     * 37-reports3.js payLines: the income and deduction lines [code, amount] of one row, before they are put into the columns
     * of a report (also used by PayrollRecap for the reports per wage type).
     *
     * @return array{0: array<int, array{0:string, 1:float}>, 1: array<int, array{0:string, 1:float}>}
     */
    public function lines(array $x): array
    {
        $c = $x['calc'] ?? [];
        $n = fn ($v) => is_numeric($v) ? (float) $v : 0.0;
        $gross = $n($c['gross'] ?? 0) ?: ($n($c['basic'] ?? 0) ?: $n($x['upah'] ?? 0));
        $tk = $this->tk;
        $g = $gross ?: $n($c['basic'] ?? 0);
        $cap = $n($tk['maks_gaji_jp'] ?? 0) ?: $g;
        $jb = min($g, $cap);
        $jkk = self::jsRound($g * $n($tk['jkk'] ?? 0) / 100);
        $jkm = self::jsRound($g * $n($tk['jk'] ?? 0) / 100);
        $jhtC = self::jsRound($g * $n($tk['jht_p'] ?? 0) / 100);
        $jhtE = self::jsRound($g * $n($tk['jht_tk'] ?? 0) / 100);
        $tkE = array_key_exists('tkE', $c) && $c['tkE'] !== null ? $n($c['tkE']) : $jhtE + self::jsRound($jb * $n($tk['jp_tk'] ?? 0) / 100);
        $jpE = max(0, $tkE - $jhtE);
        // the BPJS TK parts of the calculation when the result has them (37h-paysetup.js tkParts)
        if (is_array($c['tk'] ?? null)) {
            $t = $c['tk'];
            [$jkk, $jkm, $jhtE, $jpE] = [$n($t['jkk'] ?? 0), $n($t['jkm'] ?? 0), $n($t['jhtE'] ?? 0), $n($t['jpE'] ?? 0)];
        }
        $risk = $jkk + $jkm;

        $inc = [['I01', $n($c['basic'] ?? 0)]];
        $neg = [];
        foreach ($c['comp'] ?? [] as $a) {
            $code = (string) ($a[2] ?? '');
            $m = $code !== '' ? ($this->items[$code] ?? null) : null;
            $amt = $n($a[1] ?? 0);
            $minus = $m ? $m['iod'] === 'Deduction' : $amt < 0;
            if ($code === '') {
                $code = $this->byName((string) ($a[0] ?? ''), $minus) ?: ($minus ? 'D99' : (self::BY_NAME[(string) ($a[0] ?? '')] ?? ($this->byName((string) ($a[0] ?? ''), false) ?: 'I99')));
            }
            $minus ? $neg[] = [$code, -$amt] : $inc[] = [$code, $amt];
        }
        $inc[] = ['I56', $risk];
        $inc[] = ['I59', $n($c['kesC'] ?? 0)];
        $ded = [['D03', $jhtE], ['D04', ! empty($c['dt']) ? 0.0 : $n($c['pph'] ?? 0)], ['D05', $risk], ['D06', $n($c['kesE'] ?? 0)], ['D07', $n($c['kesC'] ?? 0)], ['D08', $jpE],
            ...$this->loans($c, $n), ...$neg];

        return [$inc, $ded];
    }

    /** 37-reports3.js payLines and 37k-uat2.js upVals: the amounts per column of one row */
    private function values(array $x, string $kind): array
    {
        [$inc, $ded] = $this->lines($x);
        $v = [];
        $o = ['oi' => 0.0, 'od' => 0.0];
        foreach ([[$inc, 1], [$ded, -1]] as [$L, $side]) {
            foreach ($L as [$code, $amt]) {
                $t = $this->items[$code]['type'] ?? '';
                if ($t === $kind) {
                    $v[$code] = ($v[$code] ?? 0) + ($side < 0 && $kind !== 'Upah' ? -$amt : $amt);
                } elseif ($kind === 'Upah' && $t === '') {
                    $o[$side > 0 ? 'oi' : 'od'] += $amt;
                }
            }
        }
        $v += $o;
        // one column per category (56-hris-new.js)
        $out = [];
        foreach ($v as $k => $a) {
            $cat = $this->items[$k]['cat'] ?? '';
            $key = $cat !== '' ? 'cat:'.$cat : (string) $k;
            $out[$key] = ($out[$key] ?? 0) + $a;
        }

        return $out;
    }

    /** 37-reports3.js loanLines37 */
    private function loans(array $c, callable $n): array
    {
        $L = is_array($c['loans'] ?? null) ? $c['loans'] : [];
        $loan = $n($c['loan'] ?? 0);
        $thr = $n($c['thrLoan'] ?? 0);
        $sum = array_reduce($L, fn ($s, $v) => $s + $n($v), 0.0);
        if (! $L || self::jsRound(($sum - $loan) * 100) != 0) {
            return [['D01', $loan + $thr]];
        }
        $out = [];
        foreach ($L as $k => $v) {
            $out[] = [(string) $k, $n($v)];
        }
        if ($thr) {
            $out[] = ['D01', $thr];
        }

        return $out;
    }

    /** an active component of this name (and side) */
    private function byName(string $name, bool $deduction): string
    {
        $s = mb_strtolower($name);
        foreach ($this->active as $k) {
            if (mb_strtolower($k['nama']) === $s && ($deduction ? $k['iod'] === 'Deduction' : $k['iod'] !== 'Deduction')) {
                return $k['kode'];
            }
        }

        return '';
    }

    /** codes in the order of localeCompare with numeric: I08 < I13 < I1101 */
    public static function natural(string $a, string $b): int
    {
        preg_match_all('/\d+|\D+/', $a, $x);
        preg_match_all('/\d+|\D+/', $b, $y);
        foreach ($x[0] as $i => $p) {
            $q = $y[0][$i] ?? null;
            if ($q === null) {
                return 1;
            }
            $c = ctype_digit($p) && ctype_digit($q) ? ((int) $p <=> (int) $q) : strcasecmp($p, $q);
            if ($c !== 0) {
                return $c;
            }
        }

        return count($x[0]) < count($y[0]) ? -1 : 0;
    }

    /** text order as localeCompare for codes and IDs: case is a tie-breaker only */
    public static function text(string $a, string $b): int
    {
        return strcasecmp($a, $b) ?: strcmp($b, $a);
    }
}
