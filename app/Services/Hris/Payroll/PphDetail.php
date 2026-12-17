<?php

namespace App\Services\Hris\Payroll;

use App\Services\Hris\SalaryVault;
use App\Services\Hris\SensitiveData;
use Illuminate\Support\Facades\DB;

/**
 * The PPh 21 of the payroll by the PPh items of the 1721-A1 (01 Gaji ... 07 Tantiem/Bonus/THR, 10 Iuran Pensiun), per
 * employee and month, as Display PPh Detail and PPh-21 Analysis of the old HRIS (UAT 11-12-2026). It reads the saved
 * results only: the salary item goes to the PPh item of the employee's PPh Template ("I03:03"), else to the PPh item of the
 * Salary Item Master; the BPJS paid by the company is 05, the employee's JHT + JP is 10, a THR or bonus of the month is 07.
 * What the items do not explain of the payroll bruto (a cap, an old result) is shown as the difference, never hidden.
 */
class PphDetail
{
    public const ITEMS = ['01', '02', '03', '04', '05', '06', '07', '10'];

    private const BONUS = '/BONUS|\bTHR\b|TANTIEM|GRATIFIKASI|JASA PRODUKSI/i';

    private array $masters = [];

    private array $assign = [];

    public function __construct(private SalaryVault $vault, private SensitiveData $sensitive)
    {
    }

    /**
     * @param  int[]  $ids  employees
     * @return array<int, array<string, array>> employee id => period => month
     */
    public function months(array $ids, string $from, string $to): array
    {
        $this->load($ids);
        $out = [];
        // a payment of Monthly Salary Terminated Employee (final tax again) is shown in the resign month it corrects, also when it was paid
        // in the months after $to or in January / February of the next year (the user, 17-12-2026: Display PPh-21 is the basis to check)
        $until = (new \DateTimeImmutable($to.'-01'))->modify('+'.TerminatedPay::MONTHS.' months')->format('Y-m');
        foreach (array_chunk($ids, 500) as $part) {
            $rows = $this->db()->table('payroll_results as r')->join('payroll_runs as p', 'p.id', '=', 'r.run_id')->whereIn('r.employee_id', $part)
                ->where('r.status', '<>', 'Replaced')->whereIn('p.type', ['Salary', 'THR'])->whereBetween('p.period', [$from, $until])
                ->orderBy('p.period')->orderBy('p.type')->orderBy('r.id')->get(['r.id', 'r.employee_id', 'r.status', 'r.totals_encrypted', 'r.company_code', 'p.type', 'p.period', 'p.is_historical']);
            foreach ($rows as $r) {
                $t = json_decode($this->vault->open(SalaryVault::purpose('payroll_results.totals', $r->employee_id), $r->totals_encrypted), true, 64, JSON_THROW_ON_ERROR);
                $at = $r->type === 'Salary' && ! empty($t['final']['refinal']) ? substr((string) ($t['final']['to'] ?? $r->period), 0, 7) : $r->period;
                if ($at < $from || $at > $to) {
                    continue;
                }
                if ($at !== $r->period) {
                    $out[$r->employee_id][$at] = $this->terminated($out[$r->employee_id][$at] ?? ['p' => $at] + $this->blank($r), (int) $r->employee_id, $r, $t);

                    continue;
                }
                $m = $out[$r->employee_id][$r->period] ??= $this->blank($r);
                if ($r->type === 'THR') {
                    $m['it']['07'] = Q::add($m['it']['07'], $t['taxable'] ?? $t['total'] ?? 0);
                    $m['pphIrr'] = Q::add($m['pphIrr'], $t['pph'] ?? 0);
                } else {
                    $m = $this->salary($m, (int) $r->employee_id, $r, $t);
                }
                $out[$r->employee_id][$r->period] = $m;
            }
        }
        $this->incomeMaster($ids, $from, $to, $out);
        $this->finalTax($ids, $from, $to, $out);
        foreach ($out as $e => $ms) {
            ksort($ms);
            foreach ($ms as $p => $m) {
                $ms[$p] = $this->finish($m);
            }
            $out[$e] = $ms;
        }

        return $out;
    }

    /**
     * The Approved months of the PPh-21 Income Master (the user, 11-12-2026): shown as Income Master, not as payroll, with
     * the tax the payroll gives them (TER or Gross Up, the final tax in December or the termination month). A month with a
     * salary result of the payroll keeps the payroll, unless Link to Payroll is No in that month (B4, 14-12-2026).
     */
    private function incomeMaster(array $ids, string $from, string $to, array &$out): void
    {
        $recs = [];
        foreach (array_chunk($ids, 1000) as $part) {
            foreach (DB::connection('hris')->table('module_records')->where('collection', IncomeMaster::COLLECTION)->where('status', 'Approved')
                ->whereBetween('record_date', [substr($from, 0, 4).'-01-01', substr($to, 0, 4).'-01-01'])->whereIn('employee_id', $part)
                ->get(['id', 'collection', 'record_key', 'employee_id', 'company_code', 'record_date', 'data', 'private_encrypted']) as $r) {
                $recs[substr((string) $r->record_date, 0, 4)][] = $r;
            }
        }
        $store = app(\App\Services\Hris\ModuleStore::class);
        foreach ($recs as $year => $rows) {
            $emp = array_values(array_unique(array_map(fn ($r) => (int) $r->employee_id, $rows)));
            $data = app(PayrollData::class)->load($emp, (string) $year);
            $engine = new Engine($data);
            foreach ($rows as $r) {
                $id = (int) $r->employee_id;
                $f = $store->fields($r);
                $by = IncomeMaster::byMonth($f, (string) $year);
                // the KPP of each month of the record (the user, 14-12-2026); an old record has the KPP of the record
                $kpps = IncomeMaster::kpps($f, (string) $year);
                foreach ($engine->incomeTax($id, (string) $year) as $p => $t) {
                    $payroll = ($out[$id][$p]['status'] ?? '') !== '';
                    if ($p < $from || $p > $to || ($payroll && ! $data->incomeReplacesPayroll($id, $p))) {
                        continue;
                    }
                    // Link to Payroll = No: the Income Master replaces the payroll of the month (the user, B4 14-12-2026)
                    $m = $payroll ? $this->blank((object) ['period' => $p, 'company_code' => ($out[$id][$p]['company'] ?? '') ?: $r->company_code])
                        : ($out[$id][$p] ?? $this->blank((object) ['period' => $p, 'company_code' => $r->company_code]));
                    $m['status'] = 'Income Master';
                    $m['source'] = 'Income Master';
                    $status = $data->taxStatus($id, $p);
                    $m['ptkp'] = $status;
                    $m['cat'] = Tax::category($status);
                    $m['rate'] = $t['final'] ? '0' : Q::text($t['rate']);
                    $m['kpp'] = ($kpps[$p] ?? '') ?: $this->kpp($id, Rules::last($p));
                    $m['template'] = $this->code($id, 'PPH_TEMPLATE', Rules::last($p));
                    $m['method'] = Q::pos($t['allow']) ? 'Gross Up' : 'Netto';
                    foreach (['netto', 'gross'] as $k) {
                        foreach ($by[$p][$k] ?? [] as $code => $amount) {
                            if (in_array((string) $code, IncomeMaster::BRUTO, true) || (string) $code === IncomeMaster::PENSION) {
                                $m['it'][(string) $code] = Q::add($m['it'][(string) $code], $amount);
                            }
                        }
                    }
                    $m['it']['02'] = Q::add($m['it']['02'], $t['allow']);
                    // the bonus of the Income Master is in its bruto, as a bonus paid in the salary
                    $m['s07'] = Q::add($m['s07'], $m['it']['07']);
                    $m['bruto'] = Q::add($m['bruto'], $t['bruto']);
                    $m['pph'] = Q::add($m['pph'], Q::round($t['pph']));
                    if ($t['final']) {
                        $y = $t['year'];
                        $m['final'] = ['reason' => (string) $t['reason'], 'bruto' => Q::text(Q::round($y['bruto'])), 'prevNeto' => Q::text($y['prevNeto']), 'prevTax' => Q::text($y['prevTax']),
                            'taxDue' => Q::text(Q::round($y['tax'])), 'terPaid' => Q::text(Q::round($y['paid'])), 'last' => Q::text(Q::round($t['pph']))];
                        $m['terMonthly'] = '0';
                    }
                    $out[$id][$p] = $m;
                }
            }
        }
    }

    /**
     * A4-04 (the user, 17-12-2026): a posted PPh21 Final (run Final Tax) makes its month final in Display PPh-21 Monthly, Annual and
     * Detail: the final calculation of the result in place of TER. The PPh 21 of the month is the PPh 21 after the final, the TER
     * that was withheld stays as "PPh 21 TER of the month", and pph_final keeps before / after. The payroll itself never changes.
     */
    private function finalTax(array $ids, string $from, string $to, array &$out): void
    {
        foreach (array_chunk($ids, 500) as $part) {
            $rows = $this->db()->table('payroll_results as r')->join('payroll_runs as p', 'p.id', '=', 'r.run_id')->whereIn('r.employee_id', $part)->where('p.type', 'Final Tax')
                ->where('r.status', 'Posted')->whereBetween('p.period', [$from, $to])->orderBy('r.id')->get(['r.id', 'r.employee_id', 'r.status', 'r.totals_encrypted', 'r.company_code', 'p.period']);
            foreach ($rows as $r) {
                $t = json_decode($this->vault->open(SalaryVault::purpose('payroll_results.totals', $r->employee_id), $r->totals_encrypted), true, 64, JSON_THROW_ON_ERROR);
                $b = $t['before'] ?? [];
                $a = $t['after'] ?? [];
                $d = $t['d'] ?? [];
                $m = $out[$r->employee_id][$r->period] ?? $this->blank((object) ['period' => $r->period, 'company_code' => $r->company_code]);
                $m['status'] = $m['status'] ?: 'Posted';
                $m['ptkp'] = $m['ptkp'] ?: (string) ($t['ptkp'] ?? '');
                // the Tunjangan PPh of a Gross Up final differs from the one paid: the bruto follows the final
                $dx = Q::sub($a['tunj'] ?? 0, $b['tunj'] ?? 0);
                $m['it']['02'] = Q::add($m['it']['02'], $dx);
                $m['bruto'] = Q::add($m['bruto'], $dx);
                $m['terMonthly'] = Q::text($m['pph']);
                // "before" is all PPh 21 withheld in the month (with a THR / bonus run of the month, which stays in pphIrr)
                $m['pph'] = Q::sub($a['pph'] ?? 0, $m['pphIrr']);
                $m['final'] = ['reason' => (string) ($t['reason'] ?? ''), 'n' => (string) ($t['n'] ?? ''), 'bruto' => Q::text($d['bruto'] ?? 0), 'bj' => Q::text($d['bj'] ?? 0),
                    'iur' => Q::text($d['iur'] ?? 0), 'neto' => Q::text($d['neto'] ?? 0), 'prevNeto' => '0', 'netoTax' => Q::text($d['netoTax'] ?? 0), 'pt' => Q::text($d['pt'] ?? 0),
                    'pkp' => Q::text($d['pkp'] ?? 0), 'tax' => Q::text($d['tax'] ?? 0), 'prevTax' => '0', 'taxDue' => Q::text($d['tax'] ?? 0), 'terPaid' => Q::text($d['terPaid'] ?? 0),
                    'last' => Q::text($a['pph'] ?? 0), 'by' => 'PPh21 Final'];
                $m['pph_final'] = ['id' => (int) $r->id, 'before' => Q::text($b['pph'] ?? 0), 'after' => Q::text($a['pph'] ?? 0), 'difference' => Q::text(Q::sub($b['pph'] ?? 0, $a['pph'] ?? 0))];
                $out[$r->employee_id][$r->period] = $m;
            }
        }
    }

    /**
     * The tax profile of employees on a date: KPP (code, name, company NPWP), the employee's NPWP, PPh template and method.
     * The NPWP numbers are whole only for a user who may export ($full); otherwise the last 4 digits.
     */
    public function info(array $ids, string $date, bool $full): array
    {
        $this->load($ids);
        $out = [];
        foreach (array_chunk($ids, 500) as $part) {
            foreach ($this->db()->table('employees')->whereIn('id', $part)->get(['id', 'company_code', 'tax_number_encrypted', 'tax_number_last4']) as $e) {
                $kpp = $this->kpp((int) $e->id, $date);
                $tpl = $this->code((int) $e->id, 'PPH_TEMPLATE', $date);
                $npwp = $this->masters['npwp'][$kpp] ?? null;
                $out[$e->id] = ['company_code' => $e->company_code, 'kpp' => $kpp, 'kpp_name' => (string) ($this->masters['/kpp'][$kpp]['nama'] ?? ''),
                    'company_npwp' => $npwp === null ? '' : ($full && isset($npwp['npwp']['encrypted']) ? (string) $this->sensitive->open('master:/npwp_perusahaan:npwp', $npwp['npwp']['encrypted'])
                        : (string) SensitiveData::mask($npwp['npwp']['last4'] ?? '', isset($npwp['npwp']['encrypted']))),
                    'npwp' => $e->tax_number_encrypted === null ? '' : ($full ? (string) $this->sensitive->open('employee:tax_number', $e->tax_number_encrypted) : (string) SensitiveData::mask($e->tax_number_last4, true)),
                    'ptkp' => $this->code((int) $e->id, 'PTKP', $date), 'template' => $tpl, 'template_name' => (string) ($this->masters['/pph_template'][$tpl]['nama'] ?? ''),
                    'method' => $this->method($tpl)];
            }
        }

        return $out;
    }

    /** The PPh template as the old HRIS shows it: per PPh item the salary items, split in Netto and Gross Up (Mix). */
    public function template(string $code): array
    {
        // read again: PPh Template · PPh Items changes the template and opens it at once
        $this->masters = [];
        $this->load([]);
        $t = $this->masters['/pph_template'][$code] ?? null;
        if ($t === null) {
            return [];
        }
        $map = $this->taxMap($code);
        $gu = array_values(array_filter(array_map(fn ($x) => strtoupper(trim($x)), explode(',', (string) ($t['gu_comp'] ?? '')))));
        $method = $this->method($code);
        $rows = [];
        foreach ($map ?? [] as $item => $nn) {
            $i = $this->masters['/komponen_gaji'][$item] ?? [];
            // Natura Group: HRIS has no natura groups yet (blank, as most items of the old HRIS)
            $rows[] = ['pph' => $nn ?: (($i['iod'] ?? '') === 'Deduction' ? '01' : '03'), 'code' => $item, 'name' => (string) ($i['nama'] ?? ''), 'iod' => (string) ($i['iod'] ?? ''),
                'method' => (string) ($i['value_type'] ?? '') ?: 'Monthly', 'type' => (string) ($i['metode'] ?? ''), 'source' => (string) ($i['sistem'] ?? '') ?: 'Payroll', 'natura_code' => '', 'natura_name' => '', 'known' => $i !== [],
                'part' => $method === 'Gross Up' || ($method === 'Mix' && (in_array($item, $gu, true) || ($item === 'I01' && in_array('BASIC', $gu, true)))) ? 'Gross Up' : 'Netto'];
        }

        return ['code' => $code, 'name' => (string) ($t['nama'] ?? $code), 'method' => $method, 'all_items' => $map === null, 'none' => $map === [], 'rows' => $rows,
            'items' => array_map(fn ($r) => ['code' => $r['record_key'], 'name' => (string) (json_decode($r['data'], true)['nama'] ?? '')], $this->pphItems())];
    }

    private function salary(array $m, int $id, object $r, array $t): array
    {
        $tpl = $this->code($id, 'PPH_TEMPLATE', Rules::last($r->period));
        $map = $this->taxMap($tpl);
        $m['status'] = $r->status;
        $m['company'] = (string) $r->company_code;
        $m['ptkp'] = (string) ($t['ptkp'] ?? '');
        $m['cat'] = (string) ($t['cat'] ?? '');
        $m['rate'] = Q::text($t['rate'] ?? 0);
        $m['dt'] = (bool) ($t['dt'] ?? false);
        $m['pph'] = Q::add($m['pph'], $t['pph'] ?? 0);
        $m['bruto'] = Q::add($m['bruto'], $t['bruto'] ?? 0);
        // the KPP the payroll result used (saved in its totals), else the KPP in force at the end of the month (UAT A11)
        $m['kpp'] = trim((string) ($t['kpp'] ?? '')) ?: $this->kpp($id, Rules::last($r->period));
        $m['method'] = $this->method($tpl);
        $m['template'] = $tpl;
        // basic salary: as I01 of the template (or of the item master)
        if ($map === null ? ($this->masters['/komponen_gaji']['I01']['pph21'] ?? 'Taxable') !== 'Not taxable' : isset($map['I01'])) {
            $nn = ($map['I01'] ?? '') ?: '01';
            $m['it'][$nn] = Q::add($m['it'][$nn] ?? 0, $t['basic'] ?? 0);
        }
        foreach ($t['comp'] ?? [] as [$code, $amount]) {
            $raw = (string) $code;
            $code = strtoupper((string) $code);
            // an imported month (from the old payroll) holds the item name where the code belongs
            $code = isset($this->masters['/komponen_gaji'][$code]) ? $code : ($this->masters['names'][strtoupper(trim($code))] ?? $code);
            $item = $this->masters['/komponen_gaji'][$code] ?? [];
            $neg = Q::cmp($amount, 0) < 0;
            if ($code === 'I52') {
                $nn = '02';
            } elseif ($item === [] || ($r->is_historical && ! $neg && preg_match(self::BONUS, $raw) === 1)) {
                // an item that is not in the Salary Item Master, or a THR / bonus of an imported month (the old payroll taxed it
                // in the salary): by its name
                $nn = preg_match(self::BONUS, $raw) === 1 ? '07' : ($neg ? '01' : '03');
            } elseif ($map !== null) {
                if (! isset($map[$code]) || ($neg && ($item['iod'] ?? '') !== 'Deduction')) {
                    continue;
                }
                $nn = $map[$code] ?: ($neg ? '01' : '03');
            } else {
                $how = (string) ($item['pph21'] ?? 'Taxable');
                if ($how === 'Not taxable' || ($neg && $how !== 'Reduces taxable income')) {
                    continue;
                }
                $nn = $neg ? '01' : '03';
            }
            // an item of 10 (pension) or another number outside 01-07 is not income: it is in the difference to the bruto
            $k = in_array($nn, self::ITEMS, true) && $nn !== '10' ? $nn : 'x';
            $m['it'][$k] = Q::add($m['it'][$k] ?? 0, $amount);
            if ($k === '07') {
                $m['s07'] = Q::add($m['s07'], $amount);
            }
        }
        $tk = $t['tk'] ?? [];
        // a template with NONE taxes nothing, not even the BPJS paid by the company
        if ($map !== []) {
            $m['it']['05'] = Q::add($m['it']['05'], $t['kesC'] ?? 0, $tk['jkk'] ?? 0, $tk['jkm'] ?? 0);
        }
        $m['it']['10'] = Q::add($m['it']['10'], $t['tkE'] ?? 0);
        if (isset($t['final'])) {
            $f = $t['final'];
            $m['final'] = ['reason' => (string) ($f['reason'] ?? '')] + array_map(fn ($v) => is_array($v) ? null : Q::text($v ?? 0), array_intersect_key($f,
                array_flip(['n', 'bruto', 'bj', 'iur', 'neto', 'prevNeto', 'netoTax', 'pt', 'pkp', 'tax', 'prevTax', 'taxDue', 'terPaid', 'last'])));
            $m['terMonthly'] = Q::text($t['terMonthly'] ?? 0);
        }

        return $m;
    }

    /**
     * A payment of Monthly Salary Terminated Employee added to the resign month it corrects: its items, bruto and PPh 21 (the difference of
     * the final tax, D04), the final tax again, and per payment the month it was processed in with the PPh 21 before / after / difference.
     */
    private function terminated(array $m, int $id, object $r, array $t): array
    {
        $x = $this->salary(['p' => $m['p']] + $this->blank($r), $id, $r, $t);
        foreach ($x['it'] as $k => $v) {
            $m['it'][$k] = Q::add($m['it'][$k] ?? 0, $v);
        }
        foreach (['bruto', 'pph', 's07'] as $k) {
            $m[$k] = Q::add($m[$k], $x[$k]);
        }
        foreach (['status', 'ptkp', 'cat', 'kpp', 'method', 'template'] as $k) {
            if (($m[$k] ?? '') === '') {
                $m[$k] = $x[$k];
            }
        }
        $m['final'] = $x['final'];
        $c = TerminatedPay::correction($t) ?? [];
        $m['corrections'][] = ['processed_in' => $r->period, 'status' => $r->status, 'bruto' => $c['difference']['bruto'] ?? '0', 'pph_before' => $c['before']['pph'] ?? '0',
            'pph_after' => $c['after']['pph'] ?? '0', 'pph' => $c['difference']['pph'] ?? '0'];

        return $m;
    }

    private function blank(object $r): array
    {
        return ['p' => $r->period, 'source' => 'Payroll', 'status' => '', 'company' => (string) $r->company_code, 'ptkp' => '', 'cat' => '', 'rate' => '0', 'dt' => false, 'kpp' => '', 'method' => '', 'template' => '',
            'it' => array_fill_keys(self::ITEMS, Q::n(0)), 'bruto' => Q::n(0), 'pph' => Q::n(0), 'pphIrr' => Q::n(0), 's07' => Q::n(0), 'final' => null, 'terMonthly' => null, 'corrections' => []];
    }

    private function finish(array $m): array
    {
        unset($m['it']['x']);
        $reg = Q::add(...array_map(fn ($k) => $m['it'][$k], ['01', '02', '03', '04', '05', '06']));
        // the bruto of the salary result is the truth; what the items do not explain is shown as a difference
        // a bonus paid in the salary (07) is in the salary bruto; a THR / bonus run of the month is not
        $diff = Q::sub($m['bruto'], $reg, $m['s07']);
        $m['total'] = Q::text(Q::add($m['bruto'], Q::sub($m['it']['07'], $m['s07'])));
        unset($m['s07']);
        $m['it'] = array_map(fn ($v) => Q::text($v), $m['it']);
        $m['reg'] = Q::text($reg);
        $m['diff'] = Q::text(Q::zero($diff) ? 0 : $diff);
        $m['bruto'] = Q::text($m['bruto']);
        $m['pph'] = Q::text($m['pph']);
        $m['pphIrr'] = Q::text($m['pphIrr']);
        $m['pphAll'] = Q::text(Q::add($m['pph'], $m['pphIrr']));

        return $m;
    }

    /** null = the template lists no items (the item master decides); [] = NONE (nothing taxed); else item => PPh item */
    private function taxMap(?string $tpl): ?array
    {
        $v = trim((string) ($this->masters['/pph_template'][(string) $tpl]['pph_items'] ?? ''));
        if ($v === '') {
            return null;
        }
        if (strtoupper($v) === 'NONE') {
            return [];
        }
        $out = [];
        foreach (preg_split('/[,\s]+/', $v) as $x) {
            [$c, $n] = array_pad(explode(':', $x, 2), 2, '');
            $c = strtoupper(trim($c));
            if ($c !== '') {
                $out[$c] = $out[$c] ?? (trim($n) === '' ? '' : str_pad(trim($n), 2, '0', STR_PAD_LEFT));
            }
        }

        return $out;
    }

    private function method(?string $tpl): string
    {
        $v = (string) ($this->masters['/pph_template'][(string) $tpl]['metode'] ?? '');

        return match (true) {
            $tpl === null || $tpl === '' => '', stripos($v, 'mix') !== false => 'Mix', stripos($v, 'gross up') !== false => 'Gross Up',
            preg_match('/borne|netto/i', $v) === 1 => 'Netto', default => 'Gross'
        };
    }

    /**
     * The KPP in force on a date. Unlike code(), never the first (later) record when none starts on or before the date: a month
     * before the first KPP record has no KPP (blank) instead of the KPP of a later month (UAT A11, 14-12-2026).
     */
    private function kpp(int $id, string $date): string
    {
        $out = '';
        foreach ($this->assign['KPP'][$id] ?? [] as $r) {
            $out = $r['from'] <= $date ? (string) $r['code'] : $out;
        }

        return $out;
    }

    private function code(int $id, string $type, string $date): string
    {
        $out = null;
        foreach ($this->assign[$type][$id] ?? [] as $r) {
            $out = $r['from'] <= $date ? $r : $out;
        }
        $out ??= $this->assign[$type][$id][0] ?? null;

        return (string) ($out['code'] ?? '');
    }

    private function load(array $ids): void
    {
        if (! $this->masters) {
            foreach (['/komponen_gaji', '/pph_template', '/kpp'] as $c) {
                foreach ($this->db()->table('master_records')->where('collection', $c)->where('status', '!=', 'Deleted')->get(['record_key', 'data']) as $r) {
                    $this->masters[$c][$r->record_key] = json_decode((string) $r->data, true) ?: [];
                }
            }
            foreach ($this->masters['/komponen_gaji'] ?? [] as $code => $d) {
                $this->masters['names'][strtoupper(trim((string) ($d['nama'] ?? '')))] ??= (string) $code;
            }
            foreach ($this->db()->table('master_records')->where('collection', '/npwp_perusahaan')->where('status', 'Active')->orderBy('record_key')->get(['data']) as $r) {
                $d = json_decode((string) $r->data, true) ?: [];
                $this->masters['npwp'][(string) ($d['kode_kpp'] ?? '')] ??= $d;
            }
        }
        $new = array_values(array_filter($ids, fn ($i) => ! isset($this->assign['_'][$i])));
        foreach (array_chunk($new, 500) as $part) {
            foreach ($part as $i) {
                $this->assign['_'][$i] = true;
            }
            foreach ($this->db()->table('employee_assignments')->whereIn('employee_id', $part)->whereIn('type', ['KPP', 'PPH_TEMPLATE', 'PTKP'])->where('is_active', true)
                ->orderBy('effective_from')->orderBy('id')->get(['employee_id', 'type', 'code', 'effective_from']) as $a) {
                $this->assign[$a->type][$a->employee_id][] = ['code' => (string) $a->code, 'from' => (string) $a->effective_from];
            }
            // the KPP and PPh Template of the C&B Diary exceptions in their months (the user, 11-12-2026)
            foreach (CnbOverride::load($part) as $i => $types) {
                foreach (array_intersect_key($types, ['KPP' => 1, 'PPH_TEMPLATE' => 1]) as $type => $ex) {
                    $this->assign[$type][$i] = CnbOverride::apply($this->assign[$type][$i] ?? [], $ex, 'from', ['code' => 'code']);
                }
            }
        }
    }

    private function pphItems(): array
    {
        return $this->db()->table('master_records')->where('collection', '/komponen_pph')->where('status', 'Active')->orderBy('record_key')->get(['record_key', 'data'])
            ->map(fn ($r) => ['record_key' => $r->record_key, 'data' => $r->data])->all();
    }

    private function db()
    {
        return DB::connection('hris');
    }
}
