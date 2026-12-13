<?php

namespace App\Services\Hris\Payroll;

use Brick\Math\BigRational;

/** THR by the THR Setup: who gets it, the length of service at the cut-off date, the amounts and the monthly tax. */
final class Thr
{
    /**
     * THR Name "Tax of Terminated Employees": TER (the default: as an employee, TER of the month with and without the THR, the final of the
     * resign month stays; as Proint, the user, 13-12-2026), Mantan Pegawai or Re-final (the user, 12-12-2026)
     */
    private string $leaverTax = 'TER';

    /** @var ?array{0:string, 1:BigRational} the salary the THR was taxed with at Generate, kept at Post */
    private ?array $base = null;

    public function __construct(private PayrollData $data, private Engine $engine)
    {
    }

    /**
     * Post uses the salary the THR was taxed with at Generate (Proint: the December salary is processed, the THR is processed, then the
     * salary is processed again with the last changes; the THR tax does not change; the user, 13-12-2026). Null = choose it again.
     */
    public function keepBase(?array $totals): void
    {
        $this->base = isset($totals['basePeriod'], $totals['month']) ? [(string) $totals['basePeriod'], Q::n($totals['month'])] : null;
    }

    /** @return ?array<string, mixed> null = this employee gets nothing */
    public function calculate(int $employeeId, string $period, array $t): ?array
    {
        $e = $this->data->employee($employeeId, $period);
        $cut = (string) $t['cutoff'];
        $this->leaverTax = in_array($t['leaver_tax'] ?? '', ['Re-final', 'Mantan Pegawai'], true) ? $t['leaver_tax'] : 'TER';
        // Applies To (the user, 13-12-2026: the THR is registered for companies, work locations or business groups, e.g. THR Natal without
        // Sugarcane, which is paid once a year at Idul Fitri): only employees whose value on the period is one of the codes
        if (! ThrSetup::applies($t, $e, fn (string $company) => (string) ($this->data->master('/perusahaan', $company)['kode_grup_bisnis'] ?? ''))) {
            return null;
        }
        if (($t['member'] ?? '') !== '') {
            return $this->byItems($e, $employeeId, $period, $t);
        }
        if (trim((string) ($t['komponen'] ?? '')) !== '') {
            return $this->byComponents($e, $employeeId, $period, $t);
        }
        $list = fn (string $k) => array_filter(array_map('trim', explode(',', (string) ($t[$k] ?? ''))), fn ($x) => $x !== '');
        $religions = $list('agama');
        $foreign = $e['foreign'] || ($e['nationality'] !== '' && ! in_array(strtoupper($e['nationality']), ['ID', 'IDN', 'WNI', 'INA'], true));
        $left = $e['resign'] && $e['resign'] < $cut;
        if (! $e['join'] || $e['join'] > $cut || ($religions && ! in_array($e['religion'], $religions, true)) || in_array($e['type'], $list('excl_type'), true)
            || (($t['tka_rule'] ?? '') !== 'Paid' && $foreign) || ($left && (($t['resign_rule'] ?? '') === 'Not paid' || Rules::days($e['resign'], $cut) > 30))) {
            return null;
        }
        $end = $left ? $e['resign'] : $cut;
        $months = max(0, Rules::months($e['join'], $end));
        if ($months < (int) ($t['min_mos'] ?? 0)) {
            return null;
        }
        $days = Rules::days($e['join'], $end) + 1;
        $factor = match (true) {
            $months >= 12, ($t['prorata'] ?? '') === 'No proration' => Q::n(1),
            ($t['prorata'] ?? '') === 'Days worked / 365' => Q::min(1, Q::div($days, 365)),
            default => Q::div($months, 12),
        };
        $times = fn (string $k) => Q::zero($t[$k] ?? 0) ? 1 : $t[$k];
        $base = $this->base($e, $period, (string) ($t['basis'] ?? ''), (string) ($t['kode'] ?? ''));
        if (! Q::pos($base)) {
            return null;
        }
        $parts = [[($t['kode_komponen_gaji'] ?? '') ?: 'T01', Q::round(Q::mul($base, $factor, $times('kali')))]];
        if (($t['add_code'] ?? '') !== '') {
            // the base is the amount of a salary item (add_base_code; empty = the performance allowance item of the Payroll Settings), or the
            // basic salary (+ fixed allowances); "Tunjangan Prestasi" is the old word for that salary item (the user, 11-12-2026: no fixed names)
            $basis = (string) ($t['add_basis'] ?? '');
            $more = in_array($basis, ['', 'Salary item', 'Tunjangan Prestasi'], true)
                ? $this->data->allowanceBase($e, (string) ($t['add_base_code'] ?? '') ?: $this->data->rules->tp, $period) : $this->base($e, $period, $basis);
            $amount = Q::round(Q::mul($more, $factor, $times('add_kali')));
            if (! Q::zero($amount)) {
                $parts[] = [$t['add_code'], $amount];
            }
        }
        $total = Q::add(...array_column($parts, 1));
        if (! Q::pos($total)) {
            return null;
        }

        return $this->taxed($e, $employeeId, $period, $total, $parts, ['mos' => $months, 'days' => $days, 'base' => $base, 'factor' => $factor, 'name' => $t['nama'] ?? '']);
    }

    /**
     * THR / Bonus by components, as Blue's allowance group (the user, 05-12-2026): who gets it (religion, employee type, foreigners,
     * the days of service at the cut-off date from the Join Date or the Start Date, the days after leaving); a formula of salary items of
     * the employee (with a rule such as 2*I01) prorated by the days / 365 below 12 months and times the length-of-service table;
     * an Editable item = the amount in Other Income & Deduction of the month, not prorated.
     */
    private function byComponents(array $e, int $employeeId, string $period, array $t): ?array
    {
        $cut = (string) $t['cutoff'];
        $list = fn (string $k) => array_filter(array_map('trim', explode(',', (string) ($t[$k] ?? ''))), fn ($x) => $x !== '');
        $religions = $list('agama');
        $foreign = $e['foreign'] || ($e['nationality'] !== '' && ! in_array(strtoupper($e['nationality']), ['ID', 'IDN', 'WNI', 'INA'], true));
        $from = (($t['ref_date'] ?? '') === 'Start Date' && ($e['start'] ?? '')) ? (string) $e['start'] : (string) $e['join'];
        $left = $e['resign'] && $e['resign'] < $cut;
        $after = is_numeric($t['term_days'] ?? null) ? (int) $t['term_days'] : (($t['resign_rule'] ?? '') === 'Not paid' ? -1 : 30);
        if (! $from || $from > $cut || ($religions && ! in_array($e['religion'], $religions, true)) || in_array($e['type'], $list('excl_type'), true)
            || (($t['tka_rule'] ?? '') !== 'Paid' && $foreign) || ($left && ($after < 0 || Rules::days($e['resign'], $cut) > $after))
            || Rules::days($from, $cut) < (int) ($t['min_days'] ?? 0)) {
            return null;
        }
        $end = $left ? $e['resign'] : $cut;
        $months = max(0, Rules::months($from, $end));
        if ($months < (int) ($t['min_mos'] ?? 0)) {
            return null;
        }
        $days = Rules::days($from, $end) + 1;
        $year = (int) substr($end, 0, 4);
        $inYear = ($year % 4 === 0 && $year % 100 !== 0) || $year % 400 === 0 ? 366 : 365;
        $factor = match (true) {
            $months >= 12, ($t['prorata'] ?? '') === 'No proration' => Q::n(1),
            ($t['prorata'] ?? '') === 'Months worked / 12' => Q::div($months, 12),
            default => Q::min(1, Q::div($days, $inYear)),
        };
        $times = ThrSetup::times(ThrSetup::los((string) ($t['los'] ?? '')), $months);
        $pack = $this->engine->package($employeeId, $period);
        $have = [];
        foreach ($pack['items'] as [$code, $amount]) {
            $have[(string) $code] = Q::add($have[(string) $code] ?? 0, $amount);
        }
        $have['I01'] ??= $pack['basic'];
        $other = [];
        foreach ($this->data->other($employeeId, $period) as [$code, $amount]) {
            $other[$code] = Q::add($other[$code] ?? 0, $amount);
        }
        $parts = [];
        $base = Q::n(0);
        foreach (ThrSetup::components((string) $t['komponen']) as $c) {
            if ($c['editable']) {
                $amount = Q::round($other[$c['code']] ?? 0);
            } else {
                $sum = Q::n(0);
                foreach ($c['terms'] as [$item, $k]) {
                    $sum = Q::add($sum, Q::mul($item === '' ? 1 : ($have[$item] ?? 0), $k));
                }
                $base = Q::add($base, $sum);
                $amount = Q::round(Q::mul($sum, $factor, $times));
            }
            if (Q::pos($amount)) {
                $parts[] = [$c['code'], $amount];
            }
        }
        $total = Q::add(0, ...array_column($parts, 1));
        if (! Q::pos($total)) {
            return null;
        }

        return $this->taxed($e, $employeeId, $period, $total, $parts, ['mos' => $months, 'days' => $days, 'base' => $base, 'factor' => $factor, 'times' => $times, 'name' => $t['nama'] ?? '']);
    }

    /**
     * THR as Blue (the user, 06-12-2026): THR Name (member type All Employee, Employee or Religion, employee types), THR Items of type
     * F (formula of salary items), A (average of the formula over posted months) or E (Editable: Other Income & Deduction of the month),
     * each prorated by its Service Period template: by Month the ratio of the months of service; by Date the days / proportional days below
     * 12 months (from 12 months the ratio of the template, 1 without one). The THR Policy: the join day, the minimum service, one THR only.
     * Items of THR Item Master with PPh = No are paid without tax; Generate with PPh = No takes no tax at all.
     */
    private function byItems(array $e, int $employeeId, string $period, array $t): ?array
    {
        $cut = (string) $t['cutoff'];
        $opt = (array) ($t['opt'] ?? []);
        $policy = $this->data->rules->policy;
        $list = fn (string $k) => array_filter(array_map('trim', preg_split('/[,\s]+/', (string) ($t[$k] ?? ''))), fn ($x) => $x !== '');
        $member = (string) ($t['member'] ?? 'All Employee');
        if (($member === 'Religion' && ! in_array($e['religion'], $list('agama'), true)) || ($member === 'Employee' && ! in_array((string) $e['no'], $list('karyawan'), true))) {
            return null;
        }
        if (($types = $list('tipe')) && ! in_array($e['type'], $types, true)) {
            return null;
        }
        // Member Type Criteria (Blue's Allowance Group "Group Member By" + Member List; the user, 10-12-2026): the employee's values of the
        // chosen criteria, joined by ";", must be one of the ticked combinations
        // the business group is the one of the employee's company (the user, 13-12-2026: THR Natal not for Sugarcane)
        $e['group'] = (string) ($this->data->master('/perusahaan', (string) $e['company'])['kode_grup_bisnis'] ?? '');
        if ($member === 'Criteria' && ! isset(ThrSetup::members($t)[ThrSetup::memberKey($t, $e)])) {
            return null;
        }
        $foreign = $e['foreign'] || ($e['nationality'] !== '' && ! in_array(strtoupper($e['nationality']), ['ID', 'IDN', 'WNI', 'INA'], true));
        if (($t['tka_rule'] ?? '') !== 'Paid' && $foreign) {
            return null;
        }
        if (($policy['thr_multi'] ?? 'Yes') === 'No' && $this->data->otherThr($employeeId, substr($period, 0, 4), (string) ($t['kode'] ?? ''))) {
            return null;
        }
        $from = (($t['ref_date'] ?? '') === 'Start Date' && ($e['start'] ?? '')) ? (string) $e['start'] : (string) $e['join'];
        $day = (int) ($policy['thr_join_day'] ?? 0);
        if ($from && $day > 0 && (int) substr($from, 8, 2) > $day) {
            // joined after the day of the THR Policy: the service counts from the next month (as Blue)
            $from = (new \DateTimeImmutable(substr($from, 0, 7).'-01'))->modify('+1 month')->format('Y-m-d');
        }
        $left = $e['resign'] && $e['resign'] < $cut;
        $after = ($t['proc_term'] ?? '') === 'No' ? -1 : (is_numeric($t['term_days'] ?? null) ? (int) $t['term_days'] : -1);
        if (! $from || $from > $cut || ($left && ($after < 0 || Rules::days($e['resign'], $cut) > $after))) {
            return null;
        }
        $end = $left ? $e['resign'] : $cut;
        // Eligible for Allowance of the THR Name (months and days, as Blue); empty = the THR Policy
        $minMos = is_numeric($t['min_mos'] ?? null) ? (int) $t['min_mos'] : (int) ($policy['thr_min_mos'] ?? 0);
        $minDays = is_numeric($t['min_days'] ?? null) ? (int) $t['min_days'] : (int) ($policy['thr_min_days'] ?? 0);
        $min = (new \DateTimeImmutable($from))->modify('+'.$minMos.' months')->modify('+'.$minDays.' days')->format('Y-m-d');
        if ($min > $end) {
            return null;
        }
        $months = max(0, Rules::months($from, $end));
        $days = Rules::days($from, $end) + 1;
        $byDate = ($opt['by'] ?? 'Month') === 'Date';
        $prop = max(1, (int) ($opt['days'] ?? 365));
        $templates = [];
        foreach ($this->data->moduleRecords('/thr_service_period') as $r) {
            $templates[strtoupper((string) $r->record_key)] = ThrSetup::periods((string) ($r->fields['baris'] ?? ''));
        }
        $taxFree = [];
        foreach ($this->data->moduleRecords('/thr_item') as $r) {
            if (($r->fields['pph'] ?? 'Yes') === 'No') {
                $taxFree[strtoupper((string) $r->record_key)] = true;
            }
        }
        $pack = $this->engine->package($employeeId, $period);
        $have = [];
        foreach ($pack['items'] as [$code, $amount]) {
            $have[(string) $code] = Q::add($have[(string) $code] ?? 0, $amount);
        }
        $have['I01'] ??= $pack['basic'];
        $other = [];
        foreach ($this->data->other($employeeId, $period) as [$code, $amount]) {
            $other[$code] = Q::add($other[$code] ?? 0, $amount);
        }
        $sum = function (array $terms, array $values): BigRational {
            $s = Q::n(0);
            foreach ($terms as [$item, $k]) {
                $s = Q::add($s, Q::mul($item === '' ? 1 : ($values[$item] ?? 0), $k));
            }

            return $s;
        };
        $parts = [];
        $base = Q::n(0);
        $taxable = Q::n(0);
        $ratios = [];
        $overridden = [];
        foreach (ThrSetup::items((string) ($t['items'] ?? '')) as $it) {
            if ($it['type'] === 'E') {
                $amount = Q::round($other[$it['code']] ?? 0);
            } elseif (array_key_exists($it['code'], $other)) {
                // override (the user, 11-12-2026): an amount in Other Income & Deduction of the THR month for a Formula/Average item replaces
                // the formula for that employee only, as the final amount (not prorated); the others keep the formula
                $amount = Q::round($other[$it['code']]);
                $overridden[] = $it['code'];
            } else {
                if ($it['type'] === 'A') {
                    if (substr($it['start'], 0, 4) !== substr($period, 0, 4)) {
                        throw new \App\Http\Controllers\Hris\HrisStop(422, 'THR_AVERAGE', 'The average period of '.$it['code'].' ('.$it['start'].' to '.$it['end'].') must be in the year of the THR.');
                    }
                    $n = 0;
                    $total = Q::n(0);
                    for ($p = $it['start']; $p <= $it['end']; $p = (new \DateTimeImmutable($p.'-01'))->modify('+1 month')->format('Y-m')) {
                        $c = $this->data->posted($employeeId, $p);
                        if ($c === null) {
                            continue;
                        }
                        $values = ['I01' => Q::n($c['basic'] ?? 0)];
                        foreach ($c['comp'] ?? [] as [$code, $amount]) {
                            $values[(string) $code] = Q::add($values[(string) $code] ?? 0, $amount);
                        }
                        $total = Q::add($total, $sum(ThrSetup::termsFor($it, (string) ($e['template'] ?? '')), $values));
                        $n++;
                    }
                    $value = $n ? Q::div($total, $n) : Q::n(0);
                } else {
                    $value = $sum(ThrSetup::termsFor($it, (string) ($e['template'] ?? '')), $have);
                }
                $periods = $templates[$it['period']] ?? null;
                $ratio = $periods === null ? Q::n(1) : (ThrSetup::ratioOf($periods, $months) ?? Q::n(0));
                if ($byDate && $months < 12) {
                    $ratio = Q::min(1, Q::div($days, $prop));
                }
                $ratios[$it['code']] = $ratio;
                $base = Q::add($base, $value);
                $amount = Q::round(Q::mul($value, $ratio));
            }
            if (Q::pos($amount)) {
                $parts[] = [$it['code'], $amount];
            }
        }
        $full = Q::add(0, ...array_column($parts, 1));
        // THR paid in two parts (THR Process Entry, as Blue): the first payment is a percentage of the THR; THR Lalu pays the rest,
        // the whole THR less what this THR already paid in the year (the user, 06-12-2026)
        $pct = (int) ($opt['pct'] ?? 100);
        if (! empty($opt['lalu'])) {
            $prev = $this->data->thrPaid($employeeId, substr($period, 0, 4), (string) ($t['kode'] ?? ''), $period);
            $parts = array_map(fn ($x) => [$x[0], Q::max(0, Q::sub($x[1], $prev[$x[0]] ?? 0))], $parts);
        } elseif ($pct > 0 && $pct < 100) {
            $parts = array_map(fn ($x) => [$x[0], Q::round(Q::pct($x[1], $pct))], $parts);
        }
        $parts = array_values(array_filter($parts, fn ($x) => Q::pos($x[1])));
        foreach ($parts as [$code, $amount]) {
            if (! isset($taxFree[$code])) {
                $taxable = Q::add($taxable, $amount);
            }
        }
        $total = Q::add(0, ...array_column($parts, 1));
        if (! Q::pos($total)) {
            return null;
        }
        $monthly = ($opt['pay'] ?? 'Cash') === 'Monthly';
        if ($monthly && $e['resign'] && $e['resign'] < $period.'-01') {
            throw new \App\Http\Controllers\Hris\HrisStop(422, 'THR_PAYMENT', 'Left before '.$period.', so there is no monthly salary to pay this THR with. Generate this employee with Payment Cash.');
        }
        $info = ['mos' => $months, 'days' => $days, 'base' => $base, 'factor' => $ratios ? reset($ratios) : Q::n(1), 'ratios' => $ratios, 'name' => $t['nama'] ?? '', 'by' => $byDate ? 'Date' : 'Month',
            'pay' => $monthly ? 'Monthly' : 'Cash', 'pct' => empty($opt['lalu']) ? $pct : 100, 'lalu' => ! empty($opt['lalu']), 'full' => $full, 'override' => $overridden];
        if ($monthly) {
            // paid with the salary of the month: the monthly payroll takes the tax of the salary and the THR together
            $out = ['total' => $total, 'parts' => $parts, 'taxable' => $taxable, 'pph' => Q::n(0), 'rate' => Q::n(0)] + $info + ['ptkp' => $st = $this->data->taxStatus($employeeId, $period), 'cat' => Tax::category($st)];
        } elseif (($opt['pph'] ?? true) === false || ! Q::pos($taxable)) {
            $out = ['total' => $total, 'parts' => $parts, 'taxable' => Q::n(0), 'pph' => Q::n(0), 'noTax' => true, 'rate' => Q::n(0)] + $info + ['ptkp' => $st = $this->data->taxStatus($employeeId, $period), 'cat' => Tax::category($st)];
        } else {
            // PPh Borne by Company gets the allowance too (the user, 10-12-2026: "Ya, dapat I52")
            $out = in_array($this->data->taxMethod($employeeId, $period), ['Gross Up', 'Mix', 'Netto'], true) || $this->data->borneByCompany($employeeId, $period)
                ? $this->grossedUp($employeeId, $period, $taxable, $total, $parts, $info)
                : ['taxable' => $taxable] + $this->taxed($e, $employeeId, $period, $taxable, $parts, $info, $total);
        }

        // a THR is never cut by loan installments (the user, 10-12-2026)
        return $out;
    }

    /**
     * Tunjangan PPh-21 (I52, as Blue's Allowance Item "Tunjangan PPh-21"): an employee whose tax the company bears (PPh 21 template Gross Up,
     * Mix or PPh Borne by Company) gets the tax of the THR as an allowance, so the THR is paid in full: X with TER(month + THR + X) - TER(month) = X (the user, 10-12-2026).
     */
    private function grossedUp(int $employeeId, string $period, BigRational $taxable, BigRational $total, array $parts, array $info): array
    {
        $status = $this->data->taxStatus($employeeId, $period);
        [$basePeriod, $month] = $this->taxBase($employeeId, $period);
        $r = $this->data->tax->grossUpMonth($status, Q::add($month, $taxable), $month);
        $x = Q::max(0, $r['X']);
        if (Q::pos($x)) {
            $parts[] = ['I52', $x];
        }

        return ['total' => Q::add($total, $x), 'parts' => $parts, 'taxable' => Q::add($taxable, $x)] + $info + ['ptkp' => $status, 'cat' => Tax::category($status),
            'rate' => $r['rate'], 'month' => $month, 'basePeriod' => $basePeriod, 'pph' => $x, 'gu' => ['X' => $x, 'tG' => $r['tG'], 'tN' => $r['tN']]];
    }

    /** The tax of the THR first (TER of the month before with and without it); the monthly payroll of the month finalizes it. */
    /**
     * The THR is taxed with the income of its own month (the user, 13-12-2026: "sy tdk ingin menggunakan gaji bulan lalu ... gaji bulan
     * ini + THR saja walaupun blm terproses"): the bruto of that salary when it is processed or posted, else the salary of the month as
     * the payroll would count it now (the package and the monthly inputs entered so far). @return array{0:string, 1:BigRational}
     */
    private function taxBase(int $employeeId, string $period): array
    {
        if ($this->base !== null) {
            return $this->base;
        }
        // the wages without the monthly uploads (the user, 13-12-2026: "Ya, tanpa upload"; the current salary, as the Current columns of
        // Salary Analysis): 1. the posted salary of the month before less its taxed upload items (Editable, e.g. Insentif Kinerja); THR
        // Natal 2026: 826 of 836 as Proint, without processing December first; 2. else the current salary of the THR month, a whole month of
        // the basic salary and the taxed fixed items (a new hire; the 5 joiners of November as Proint: "Ya, Current Desember"). The month before a January THR is in a closed year: January is used.
        $before = (new \DateTimeImmutable($period.'-01'))->modify('-1 month')->format('Y-m');
        if (substr($before, 0, 4) === substr($period, 0, 4) && ($posted = $this->data->posted($employeeId, $before)) !== null && isset($posted['bruto'])) {
            return [$before, Q::max(0, Q::sub(Q::n($posted['bruto']), $this->engine->nonWagesTaxed($employeeId, $before, $posted)))];
        }

        return [$period, $this->engine->currentBruto($employeeId, $period)];
    }

    private function taxed(array $e, int $employeeId, string $period, BigRational $total, array $parts, array $info, ?BigRational $paid = null): array
    {
        $status = $this->data->taxStatus($employeeId, $period);
        // the tax of the THR is what it adds to the TER of a month: TER(income of the month + THR) - TER(income of the month) (as Blue; the user, 04-12-2026).
        // The month is the one before the THR, as Blue: THR March 2026 matched February for 391 of 391 employees, also the 10 who left before
        // the cut-off (so a leaver of November is taxed on the income of November). A THR of January uses January (the year before is closed).
        [$basePeriod, $month] = $this->taxBase($employeeId, $period);
        $ter = fn ($v) => Q::round(Q::pct($v, $this->data->tax->rate(Tax::category($status), $v)));
        $rate = $this->data->tax->rate(Tax::category($status), Q::add($month, $total));

        $pph = Q::sub($ter(Q::add($month, $total)), $ter($month));
        $out = ['total' => $paid ?? $total, 'parts' => $parts] + $info + ['ptkp' => $status, 'cat' => Tax::category($status),
            'rate' => $rate, 'month' => $month, 'basePeriod' => $basePeriod, 'pph' => $pph];
        // paid in a month after the resign month (the user, 12-12-2026): by the THR Name either as a Mantan Pegawai (PMK 168/2023 Pasal 16(6):
        // Pasal 17 x the bruto of the tax period, BP 21, the 1721-A1 does not change; the default) or by taxing the year again (Re-final, the
        // 1721-A1 is corrected; only in the year of the resignation, a closed year is always Mantan Pegawai)
        // the tax period of a leaver ends in the resign month, or later when his PPh 21 Template ends later (PayrollData::taxEnd)
        // TER: someone whose tax period ended before the THR month (the final was done) is taxed as an employee, the final stays (as
        // Proint, the user, 13-12-2026); a PPh 21 Template that ends later still moves the final to the THR month
        $resign = $this->data->taxEnd($e);
        // the final of the year was already done in the month before the THR (e.g. a Transfer that leaves on the 1st of the THR month): the
        // year of that final is taxed again with the THR, as Proint (THR Natal 2026, a Transfer of 01-12 with a final of PKP 0 gave 0; the
        // user, 13-12-2026: "Ikuti Proint: 0")
        // only when the resign date is in the THR month (a leaver whose tax period ended before keeps TER, above)
        if ($resign !== '' && $resign >= $period && $basePeriod < $period && isset(($this->data->posted($employeeId, $basePeriod) ?? [])['final'])
            && ($again = $this->leaverFinal($e, $employeeId, $period, $total, $pph, $basePeriod)) !== null) {
            return ['thrTer' => $pph, 'refinal' => $again, 'pph' => $again['last']] + $out;
        }
        if ($this->leaverTax === 'TER' && $resign !== '' && $resign < $period) {
            return $out;
        }
        if ($resign !== '' && $resign < $period && ($this->leaverTax !== 'Re-final' || substr($resign, 0, 4) !== substr($period, 0, 4))) {
            $m = $this->data->formerTax($employeeId, $period, $total);

            return ['pph' => $m['tax'], 'mantan' => $m] + $out;
        }
        // a THR in the last month of an extended tax period gives the final tax of the year in that month
        $again = $resign === $period && $resign > substr((string) $e['resign'], 0, 7) ? $this->extendedFinal($e, $employeeId, $period, $total, $pph) : $this->leaverFinal($e, $employeeId, $period, $total, $pph);
        if ($again !== null) {
            $out['thrTer'] = $pph;
            $out['refinal'] = $again;
            $out['pph'] = $again['last'];
        }

        return $out;
    }

    /**
     * Someone who left in an earlier month of the year, whose final tax was done in the leaving month: the year is taxed again with this THR,
     * in the THR month, as Blue. The THR first has its own TER tax (above); the year then gives back or asks what differs.
     * What was paid is the tax really withheld (the leaving month as posted, with its final tax, and earlier THRs), not the monthly TER of
     * those months as Blue counts it (Blue gave back tax that was never withheld; the user, 04-12-2026). Gross-up and death are left as they are.
     */
    private function leaverFinal(array $e, int $id, string $period, BigRational $total, BigRational $thrTax, ?string $end = null): ?array
    {
        $resign = $end ?? $this->data->taxEnd($e);
        $year = substr($period, 0, 4);
        if ($resign === '' || $resign >= $period || substr($resign, 0, 4) !== $year || ($this->data->termination($id, $year)['death'] ?? false)) {
            return null;
        }
        if ($this->data->posted($id, $resign) === null) {
            return null; // the leaving month is not posted yet: its final tax will count the year
        }
        $first = str_starts_with((string) $e['join'], $year) ? (int) substr((string) $e['join'], 5, 2) : 1;
        $first = max($first, $this->data->companyMonth($id, $resign) ?? 1);
        $last = (int) substr($resign, 5, 2);
        $months = [];
        $withheld = Q::n(0);
        for ($k = $first; $k <= $last; $k++) {
            $p = sprintf('%s-%02d', $year, $k);
            $c = $this->data->posted($id, $p) ?? ['bruto' => 0, 'tkE' => 0, 'pph' => 0];
            if (isset($c['gu'])) {
                return null;
            }
            // a THR of the old HRIS (migrated) is already in the salary slip of its month
            $thr = $this->data->thr($id, $p, true, false);
            $months[] = ['bruto' => Q::add($c['bruto'], $thr['amount']), 'iur' => Q::n($c['tkE'] ?? 0), 'ter' => Q::n(0)];
            $withheld = Q::add($withheld, $c['pph'] ?? 0, $thr['tax']);
        }
        // THRs paid after leaving and before this one, and this THR, are income of the last month (they add no month for the job cost)
        $after = Q::n($total);
        for ($k = $last + 1; $k < (int) substr($period, 5, 2); $k++) {
            $thr = $this->data->thr($id, sprintf('%s-%02d', $year, $k), true, false);
            $after = Q::add($after, $thr['amount']);
            $withheld = Q::add($withheld, $thr['tax']);
        }
        $count = $this->data->taxMonths($e, (int) $year, $first, $last, array_column($months, 'bruto'));
        $months[count($months) - 1]['bruto'] = Q::add($months[count($months) - 1]['bruto'], $after);
        $f = $this->data->tax->yearly($months, $count, $this->data->taxStatus($id, $resign), 'Resign');
        $last = Q::round(Q::sub($f['taxDue'], $withheld));

        return ['from' => sprintf('%s-%02d', $year, $first), 'to' => $resign, 'bruto' => $f['bruto'], 'bj' => $f['bj'], 'iur' => $f['iur'], 'neto' => $f['neto'], 'pt' => $f['pt'],
            'pkp' => $f['pkp'], 'tax' => $f['tax'], 'layers' => $f['layers'], 'taxDue' => $f['taxDue'], 'withheld' => $withheld, 'thrTer' => $thrTax,
            'back' => Q::sub($last, $thrTax), 'last' => $last, 'refund' => Q::cmp($last, 0) < 0];
    }

    /**
     * The THR in the month the extended tax period ends (the PPh 21 Template ends after the resign month; the user, 12-12-2026, as the
     * old HRIS): the year is final here. The months from the first one to this one count (the months after leaving with no income too,
     * as the old HRIS keeps him in its tax period); what was paid is the tax withheld in the year, the THR adds its own TER first.
     */
    private function extendedFinal(array $e, int $id, string $period, BigRational $total, BigRational $thrTax): ?array
    {
        $year = substr($period, 0, 4);
        if ($this->data->termination($id, $year)['death'] ?? false) {
            return null;
        }
        $first = str_starts_with((string) $e['join'], $year) ? (int) substr((string) $e['join'], 5, 2) : 1;
        $first = max($first, $this->data->companyMonth($id, $period) ?? 1);
        $last = (int) substr($period, 5, 2);
        $months = [];
        $withheld = Q::n(0);
        for ($k = $first; $k <= $last; $k++) {
            $p = sprintf('%s-%02d', $year, $k);
            $c = $this->data->posted($id, $p) ?? ['bruto' => 0, 'tkE' => 0, 'pph' => 0];
            if (isset($c['gu'])) {
                return null;
            }
            $thr = $k < $last ? $this->data->thr($id, $p, true, false) : ['amount' => 0, 'tax' => 0];
            $months[] = ['bruto' => Q::add($c['bruto'], $thr['amount']), 'iur' => Q::n($c['tkE'] ?? 0), 'ter' => Q::n(0)];
            $withheld = Q::add($withheld, $c['pph'] ?? 0, $thr['tax']);
        }
        $months[count($months) - 1]['bruto'] = Q::add($months[count($months) - 1]['bruto'], $total);
        $f = $this->data->tax->yearly($months, $last - $first + 1, $this->data->taxStatus($id, $period), 'Resign');
        $tax = Q::round(Q::sub($f['taxDue'], $withheld));

        return ['from' => sprintf('%s-%02d', $year, $first), 'to' => $period, 'bruto' => $f['bruto'], 'bj' => $f['bj'], 'iur' => $f['iur'], 'neto' => $f['neto'], 'pt' => $f['pt'],
            'pkp' => $f['pkp'], 'tax' => $f['tax'], 'layers' => $f['layers'], 'taxDue' => $f['taxDue'], 'withheld' => $withheld, 'thrTer' => $thrTax,
            'back' => Q::sub($tax, $thrTax), 'last' => $tax, 'refund' => Q::cmp($tax, 0) < 0, 'extended' => true];
    }

    private function base(array $e, string $period, string $basis, string $code = ''): BigRational
    {
        return $basis === 'Basic salary + fixed allowances' ? Q::add($e['basic'], $this->engine->fixedAllowances($e, $period)) : $e['basic'];
    }
}
