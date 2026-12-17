<?php

namespace App\Services\Hris\Payroll;

use Brick\Math\BigRational;

/**
 * The payroll of one employee and month. It only calculates: PayrollData gives the data and nothing is saved here.
 * The rules and their order are the same as on port 3100 (see tests/Feature/Hris/PayrollEngineTest.php and the
 * comparison with the October 2026 payroll).
 */
class Engine
{
    public const VERSION = '2026.12-1';

    /** items that are calculated by BPJS and tax, so an exception changes that calculation and not an item */
    private const CALCULATED = ['D03', 'D08', 'I56', 'D06', 'I59', 'D04'];

    /** the month that is calculated, also while an earlier month is simulated */
    private string $month = '';

    /** the month of the run (the outer calculate): only it pays the back pay of a New Employee (backPay) */
    private ?string $runMonth = null;

    /** @var array<string, true> the months the run month back-pays: an earlier month of the yearly tax counts 0 there, never twice */
    private array $backPaid = [];

    public function __construct(private PayrollData $data)
    {
    }

    /** @return array<string, mixed> every amount is a BigRational; "comp" is a list of [item code, amount] */
    public function calculate(int $employeeId, string $p): array
    {
        $before = $this->month;
        $this->month = $p;
        $outer = $this->runMonth === null;
        if ($outer) {
            $this->runMonth = $p;
            $this->backPaid = [];
        }
        try {
            $e = $this->data->employee($employeeId, $p);
            $x = $this->withFinalTax($e, $p, $this->monthly($e, $p));
            $plan = $this->plan($e, $p);
            $x['prorate'] = Q::round(Q::add($plan['now'], $plan['carry']), 4);
            $x['pr'] = $plan;

            return $this->withGrossUp($e, $p, $x);
        } finally {
            $this->month = $before;
            if ($outer) {
                $this->runMonth = null;
            }
        }
    }

    /**
     * The PPh 21 of the months of the PPh-21 Income Master of a year (the user, 11-12-2026: as the old HRIS): TER in a month,
     * Netto or Gross Up; in December or the termination month the yearly tax with the payroll months, the other Income Master
     * months and the Last SPT, less the PPh 21 already paid. A month paid by the payroll is skipped (the payroll counts), unless Link to Payroll
     * of PPh-21 Employee Define is No in that month (the Income Master replaces the payroll, the user B4 14-12-2026).
     *
     * @return array<string, array{bruto:BigRational, allow:BigRational, iur:BigRational, pph:BigRational, rate:mixed, final:bool}>
     */
    public function incomeTax(int $employeeId, string $year): array
    {
        $out = [];
        $leaving = $this->data->termination($employeeId, $year);
        for ($k = 1; $k <= 12; $k++) {
            $p = sprintf('%s-%02d', $year, $k);
            if ($this->data->income($employeeId, $p) === null || ($this->data->posted($employeeId, $p) !== null && ! $this->data->incomeReplacesPayroll($employeeId, $p))) {
                continue;
            }
            $before = $this->month;
            $this->month = $p;
            try {
                $e = $this->data->employee($employeeId, $p);
                $c = $this->incomeMonth($e, $p);
                $resigned = ($e['resign'] ? $this->data->taxEnd($e) : substr((string) ($leaving['date'] ?? ''), 0, 7)) === $p;
                $row = ['bruto' => $c['bruto'], 'allow' => IncomeMaster::allowance($c), 'iur' => $c['tkE'], 'pph' => $c['pph'], 'rate' => $c['rate'], 'final' => false];
                // the last month before a move or a KPP change is final too (USER DECISION B, 13-12-2026)
                $end = $k === 12 || $resigned ? null : $this->data->periodEnd($employeeId, $p);
                if ($k === 12 || $resigned || $end !== null) {
                    $row = array_merge($row, $this->incomeFinal($e, $p, $c, $resigned ? (($leaving['death'] ?? false) ? 'Death' : 'Resign') : ($end ?? 'December')));
                }
                $out[$p] = $row;
            } finally {
                $this->month = $before;
            }
        }

        return $out;
    }

    /** The yearly tax in a month of the Income Master (December or the termination month), as withFinalTax and withGrossUp. */
    private function incomeFinal(array $e, string $p, array $c, string $reason): array
    {
        $year = substr($p, 0, 4);
        $m = (int) substr($p, 5, 2);
        $first = $this->taxFirst($e, $p);
        $status = $this->data->taxStatus($e['id'], $p);
        $spt = $this->data->lastSpt($e['id']);
        $rows = [];
        for ($k = $first; $k < $m; $k++) {
            $q = sprintf('%s-%02d', $year, $k);
            $r = $this->data->posted($e['id'], $q) ?? $this->incomeMonth($e, $q) ?? $this->data->lastPosted($e['id'], $q) ?? $this->monthly($e, $q);
            $gu = $r['gu'] ?? null;
            // a THR / Bonus of the old HRIS (migrated) is already in the salary slip of its month there: counted once (the user's colleague, 12-12-2026)
            $thr = $this->data->thr($e['id'], $q, false, false);
            $rows[] = ['b' => Q::add(Q::sub($r['bruto'], $gu['X'] ?? 0), $thr['amount']), 'X' => Q::n($gu['X'] ?? 0), 'C' => Q::add($gu ? $gu['N'] : $r['bruto'], $gu ? 0 : $thr['amount']),
                'iur' => Q::n($r['tkE']), 'own' => $gu ? Q::n(0) : Q::n($r['tkE']), 'w' => Q::add($r['pph'], $thr['tax']), 'irr' => $gu ? Q::n(0) : Q::n($thr['amount'])];
        }
        $gu = $c['gu'] ?? null;
        $rows[] = ['b' => Q::sub($c['bruto'], $gu['X'] ?? 0), 'X' => Q::n(0), 'C' => $gu ? Q::n($gu['N']) : $c['bruto'], 'iur' => Q::n($c['tkE']), 'own' => $gu ? Q::n(0) : Q::n($c['tkE']), 'w' => Q::n(0)];
        $sum = fn (string $k) => Q::add(0, ...array_column($rows, $k));
        $count = $this->data->taxMonths($e, (int) $year, $first, $m, array_map(fn ($r) => Q::add($r['b'], $r['X']), $rows));
        $paid = $sum('w');
        if (array_filter($rows, fn ($r) => Q::pos($r['X'])) || $gu) {
            $y = $this->data->tax->grossUpYear($sum('b'), $sum('C'), $sum('iur'), $sum('own'), $count, $status, $reason, $spt['net'], $spt['tax'], $sum('irr'), $this->data->mixYear($e['id'], $year, $first, $m));
            $allow = Q::sub($y['X'], $sum('X'));

            return ['bruto' => Q::add($rows[count($rows) - 1]['b'], $allow), 'allow' => $allow, 'pph' => Q::sub($y['tax'], $paid), 'final' => true, 'reason' => $reason,
                'year' => ['bruto' => Q::add($sum('b'), $y['X']), 'tax' => $y['tax'], 'paid' => $paid, 'prevNeto' => $spt['net'], 'prevTax' => $spt['tax']]];
        }
        $months = array_map(fn ($r) => ['bruto' => Q::add($r['b'], $r['X']), 'iur' => $r['iur'], 'ter' => $r['w']], $rows);
        $f = $this->data->tax->yearly($months, $count, $status, $reason, $spt['net'], $spt['tax']);

        return ['pph' => $f['last'], 'final' => true, 'reason' => $reason, 'year' => ['bruto' => $f['bruto'], 'tax' => $f['taxDue'], 'paid' => $f['terPaid'], 'prevNeto' => $spt['net'], 'prevTax' => $spt['tax']]];
    }

    /** The taxable income of a month without THR, for the THR tax: as posted, otherwise calculated now (the monthly TER base, also in December). */
    public function monthBruto(int $employeeId, string $p, bool $noUploads = false): BigRational
    {
        $posted = $noUploads ? null : $this->data->posted($employeeId, $p);
        if ($posted !== null) {
            return Q::n($posted['bruto']);
        }
        $before = [$this->month, $this->noUploads];
        $this->month = $p;
        $this->noUploads = $noUploads;
        try {
            return $this->monthly($this->data->employee($employeeId, $p), $p)['bruto'];
        } finally {
            [$this->month, $this->noUploads] = $before;
        }
    }

    /**
     * The taxed upload items of type Non Upah of a result of month $p: the THR tax base is the wages without the monthly uploads that
     * are not wages (the user, 13-12-2026: "Upah itu seluruh komponen di Wages yg dikenakan PPh21", "Ya, tanpa upload"; Insentif
     * Kinerja is an upload and Non Upah; THR Natal 2026: as Proint).
     */
    public function nonWagesTaxed(int $id, string $p, array $result): BigRational
    {
        $taxed = $this->data->taxItems($id, $p);
        $sum = Q::n(0);
        foreach (array_merge((array) ($result['comp'] ?? []), (array) ($result['allow'] ?? [])) as $c) {
            if (! is_array($c) || ! isset($c[0], $c[1])) {
                continue;
            }
            $code = (string) $c[0];
            $upload = $this->nonWageUpload($code);
            $isTaxed = $taxed !== null ? isset($taxed[strtoupper($code)]) : $this->data->item($code, 'pph21') !== 'Not taxable';
            if ($upload && $isTaxed && Q::pos(Q::n($c[1]))) {
                $sum = Q::add($sum, Q::n($c[1]));
            }
        }

        return $sum;
    }

    /**
     * An upload item (Editable or upload replaces) that is not wages (Non Upah), e.g. Insentif Kinerja: not in the THR tax base. Biaya
     * Lokasi (Non Upah, by criteria) and the wages uploads (overtime, Tunjangan Prestasi) stay, as Proint (13-12-2026).
     */
    private function nonWageUpload(string $code): bool
    {
        return ! WageType::isMainValue((string) $this->data->item($code, 'type'))
            && (strcasecmp((string) $this->data->item($code, 'metode'), 'Editable') === 0 || $this->data->uploadReplaces($code));
    }

    /**
     * The taxed current salary of a month: the basic salary and the taxed fixed items of the salary package for a whole month (the Current
     * columns of Salary Analysis), without monthly inputs, proration, benefits or upload items that are not wages. The THR tax base of a new hire without a salary in the
     * month before, as Proint (THR Natal 2026: the 5 joiners of November; the user, 13-12-2026: "Ya, Current Desember").
     */
    public function currentBruto(int $id, string $p): BigRational
    {
        $pk = $this->package($id, $p);
        $taxed = $this->data->taxItems($id, $p);
        $sum = Q::n($pk['basic']);
        foreach ($pk['items'] as [$code, $amount]) {
            $isTaxed = $taxed !== null ? isset($taxed[strtoupper((string) $code)]) : $this->data->item((string) $code, 'pph21') !== 'Not taxable';
            // an upload item that is not wages (e.g. Insentif Kinerja kept in a salary decision) is not in the base, as the month before
            if ($isTaxed && ! $this->nonWageUpload((string) $code) && Q::pos(Q::n($amount))) {
                $sum = Q::add($sum, Q::n($amount));
            }
        }

        return $sum;
    }

    /** true: the month without its upload items that are not wages, for the THR tax of the THR month (the user, 13-12-2026) */
    private bool $noUploads = false;

    /**
     * The salary package of a month for the screen (Salary History): the basic salary and the fixed items of a whole
     * month (individual, by criteria, by schedule), without monthly inputs, proration or tax.
     *
     * @return array{basic:BigRational, items:array<int, array{0:string, 1:BigRational}>}
     */
    public function package(int $employeeId, string $p, array $over = []): array
    {
        $before = $this->month;
        $this->month = $p;
        try {
            $e = $this->data->employee($employeeId, $p);

            // the job after a PCN, for the items by criteria (company, location, organization, job title, level, type)
            foreach (['company', 'location', 'department', 'title', 'level', 'type'] as $k) {
                if (($over[$k] ?? '') !== '') {
                    $e[$k] = (string) $over[$k];
                }
            }
            if (($over['level'] ?? '') !== '') {
                $e['grade'] = mb_strtoupper(mb_substr($e['level'], 0, 1));
            }
            if (($over['location'] ?? '') !== '') {
                $e['location_group'] = (string) ($this->data->master('/lokasi', $e['location'])['kode_lokasi_grup'] ?? '');
            }
            if (($over['payroll_location'] ?? '') !== '') {
                $e['payroll_location'] = (string) $over['payroll_location'];
                $e['payroll_location_group'] = (string) ($this->data->master('/lokasi', $e['payroll_location'])['kode_lokasi_grup'] ?? '');
            }
            $items = $this->items($e, $p, ['now' => Q::n(1), 'carry' => Q::n(0)]);
            // the individual items show the amount of the salary decision, not the amount the payroll pays that month
            // (the performance allowance is balanced over the year: the user, 03-12-2026)
            $own = $this->data->individual($employeeId, Rules::last($p));
            $seen = [];
            foreach ($items as $i => [$code, $amount]) {
                if (isset($own[$code])) {
                    $items[$i][1] = $this->data->isDeduction((string) $code) ? Q::n($own[$code])->negated() : Q::n($own[$code]);
                    $seen[$code] = true;
                }
            }
            foreach ($own as $code => $amount) {
                if (! isset($seen[$code]) && ! Q::zero($amount) && ! $this->data->isDeduction((string) $code)) {
                    $items[] = [(string) $code, Q::n($amount)];
                }
            }

            return ['basic' => Q::n($e['basic']), 'items' => $items];
        } finally {
            $this->month = $before;
        }
    }

    /**
     * The share of this month and of last month. Someone who joined last month before the cut-off day, but was entered after
     * the salary of last month was posted, gets the days of last month now (as the old HRIS; the user, 08-12-2026).
     */
    private function plan(array $e, string $p): array
    {
        $rules = $this->data->rules;
        $plan = $rules->plan($e['join'], $e['resign'], $p);
        // a Salary Effective Date after the join date in this month: paid from it (the user, 17-12-2026)
        $from = $this->data->newHireFrom((int) $e['id']);
        if (! $rules->full && ! $plan['deferred'] && $from !== null && $from > (string) $e['join'] && substr($from, 0, 7) === $p) {
            $plan['now'] = $rules->share($from, $e['resign'], $p);
        }
        $before = Rules::month($p, -1);
        // the carry follows the payroll of last month, not its cut-off (the user, 13-12-2026): paid last month, this month starts on the 1st;
        // not paid last month, the days of last month from the join date come now. Cut-offs differ per month, the results do not.
        $had = $rules->full ? null : $this->data->hadSalary((int) $e['id'], $before);
        if ($had === true) {
            $plan['carry'] = Q::n(0);

            return $plan;
        }
        if ($had === false && $e['join'] && substr((string) $e['join'], 0, 7) === $before) {
            if (Q::zero($plan['carry'])) {
                $plan['missed'] = true;
            }
            $plan['carry'] = $rules->share($e['join'], $e['resign'], $before);

            return $plan;
        }
        // only in the same year: the results of last year are not loaded
        if (! $rules->full && Q::zero($plan['carry']) && ! $plan['deferred'] && substr((string) $e['join'], 0, 7) === $before && substr($before, 0, 4) === substr($p, 0, 4)
            && $this->data->monthPosted($before) && $this->data->posted($e['id'], $before) === null) {
            $plan['carry'] = $rules->share($e['join'], $e['resign'], $before);
            $plan['missed'] = true;
        }

        return $plan;
    }

    /** The item of the New Hire back pay: Payroll Policy rapel_code, else I07 Rapel (+). */
    private function rapelCode(): string
    {
        return (string) ($this->data->rules->policy['rapel_code'] ?? '') ?: 'I07';
    }

    /**
     * New Hire back pay (the user, 17-12-2026, option A): month $p pays every earlier month from the Salary Effective Date of the
     * New Employee in which the employee has no salary yet: no salary result, not paid as carry and not back-paid before. Never
     * before the first payroll month of the company in HRIS (no back pay to 2020). A month is the salary of that month: the basic
     * salary and the recurring allowances of the salary decision and Salary by Criteria, prorated as the Payroll Policy prorates a
     * joiner (Components prorated: basic only or with the allowances). No performance allowance, uploads, schedules or deductions.
     *
     * @return list<array{month:string, share:string, basic:string, items:array<string, string>, amount:string}>
     */
    private function backPay(array $e, string $p, array $plan): array
    {
        $rules = $this->data->rules;
        $from = $this->data->newHireFrom((int) $e['id']);
        $first = $from === null ? null : $this->data->companyFirstMonth((string) $e['company']);
        if ($from === null || $first === null || substr($from, 0, 7) >= $p) {
            return [];
        }
        $start = max($from, (string) $e['join']);
        $paid = null;
        $out = [];
        for ($b = max(substr($start, 0, 7), $first); $b < $p; $b = Rules::month($b, 1)) {
            // last month paid now as the carry of a join after the cut-off day
            if ($b === Rules::month($p, -1) && ! Q::zero($plan['carry'])) {
                continue;
            }
            $paid ??= $this->data->salaryPaidMonths((int) $e['id'], $start, $p);
            if (isset($paid[$b])) {
                continue;
            }
            $share = $rules->full ? (Q::pos($rules->share($start, $e['resign'], $b, 'Calendar days')) ? Q::n(1) : Q::n(0)) : $rules->share($start, $e['resign'], $b);
            if (Q::zero($share)) {
                continue;
            }
            $before = $this->month;
            $this->month = $b;
            try {
                $eb = $this->data->employee((int) $e['id'], $b);
                $basic = Q::round(Q::mul($eb['basic'], $share));
                $items = [];
                $whole = $this->data->unprorated($b);
                $allow = $rules->policy['pr_comp'] === 'Basic salary only' ? Q::n(1) : $share;
                foreach ($this->data->individual((int) $e['id'], Rules::last($b)) as $code => $amount) {
                    $code = (string) $code;
                    if (in_array($code, [$rules->tp, $rules->ik, $rules->bpc], true) || ! $this->data->isIndividual($code) || $this->data->isDeduction($code)
                        || strcasecmp((string) $this->data->item($code, 'metode'), 'Editable') === 0 || ! Q::pos($amount)) {
                        continue;
                    }
                    $items[] = [$code, isset($whole[$code]) ? Q::n($amount) : Q::round(Q::mul($amount, $allow))];
                }
                $items = array_filter($this->criteria($eb, $b, $share, $items), fn ($c) => ! $this->data->isDeduction((string) $c[0]) && Q::pos($c[1]));
            } finally {
                $this->month = $before;
            }
            $sum = Q::add($basic, ...array_column($items, 1));
            if (! Q::pos($sum)) {
                continue;
            }
            $this->backPaid[$b] = true;
            $out[] = ['month' => $b, 'share' => Q::text(Q::round($share, 4)), 'basic' => Q::text($basic),
                'items' => array_map(fn ($a) => Q::text($a), array_column($items, 1, 0)), 'amount' => Q::text($sum)];
        }

        return $out;
    }

    /** The month with the monthly tax rate. $e has the salary and the job of the month that is calculated. */
    private function monthly(array $e, string $p): array
    {
        $rules = $this->data->rules;
        $plan = $this->plan($e, $p);
        $comp = $this->items($e, $p, $plan);
        // a daily item (Attendance Payment) is paid from Daily Wages Calculation: days x rate, never its monthly amount (the user, 11-12-2026)
        if ($daily = $this->data->dailyCodes()) {
            $comp = array_values(array_filter($comp, fn ($c) => ! isset($daily[$c[0]])));
            foreach ($this->data->daily($e['id'], $p) as [$code, $amount]) {
                if (! Q::zero($amount)) {
                    $comp[] = [$code, $this->data->isDeduction($code) ? $amount->negated() : $amount];
                }
            }
        }
        $bonus = $this->data->bonusCodes();
        foreach ($this->data->other($e['id'], $p) as [$code, $amount]) {
            if ($this->noUploads && $this->nonWageUpload((string) $code)) {
                continue;
            }
            // an Editable item of THR Setup (a bonus) is paid by THR & Bonus, not by the monthly payroll (the user, 05-12-2026)
            if (isset($bonus[$code])) {
                continue;
            }
            // an item calculated by THR uploaded for the THR month replaces the THR formula (OtherIncomeModule), never monthly pay
            if (strcasecmp((string) $this->data->item((string) $code, 'sistem'), 'THR') === 0) {
                continue;
            }
            $comp[] = [$code, $this->data->isDeduction($code) ? $amount->negated() : $amount];
        }
        // the medical claims of ESS of the month (EssMedicalPull, not prorated)
        foreach ($this->data->medical($e['id'], $p) as [$code, $amount]) {
            $comp[] = [$code, $this->data->isDeduction($code) ? $amount->negated() : $amount];
        }
        // Attendance Penalty (the user, 14-12-2026): the approved unpaid permissions of ESS in the cut-off period x the rate per day
        foreach ($this->penalties($e, $p) as [$code, $amount]) {
            $comp[] = [$code, $this->data->isDeduction($code) ? $amount->negated() : $amount];
        }
        // New Hire back pay (the user, 17-12-2026, option A): the months from the Salary Effective Date without a salary, on Rapel (+)
        $back = $p === $this->runMonth && ! $this->noUploads ? $this->backPay($e, $p, $plan) : [];
        foreach ($back as $b) {
            $comp[] = [$this->rapelCode(), Q::n($b['amount'])];
        }
        // Monthly Salary Terminated Employee: only the items of the salary template of the resign month (findings A2-29, 16-12-2026)
        $comp = $this->terminatedItems($e, $p, $comp);
        $x = ['basic' => Q::round(Q::mul($e['basic'], Q::add($plan['now'], $plan['carry']))), 'comp' => $comp];
        if ($back) {
            $x['rapel'] = $back;
        }
        $this->warningCut($e, $p, $x);
        $this->totals($x);
        $x['ptkp'] = $this->data->taxStatus($e['id'], $this->month);
        $x['cat'] = Tax::category($x['ptkp']);
        $x['dt'] = $this->data->borneByCompany($e['id'], $p);
        // the KPP and the NPP the result used, with the C&B Diary exceptions of the month (the user, 11-12-2026)
        $x['kpp'] = $this->data->assigned($e['id'], 'KPP', $p);
        $x['npp_tk'] = $this->data->assigned($e['id'], 'BPJS_EMPLOYMENT', $p, 'npp');
        $x['npp_kes'] = $this->data->assigned($e['id'], 'BPJS_HEALTH', $p, 'npp');
        $x['loan'] = Q::n(0);
        $x['loans'] = [];
        foreach ($this->data->loans($e['id']) as $l) {
            // a loan written off (eliminated) is not taken from that month on, also when its tenor was not shortened (migrated loans)
            $due = ! empty($l['eliminated']) && substr((string) $l['eliminated'], 0, 7) <= $p ? Q::n(0) : LoanSchedule::at($l, $p)['due'];
            // a subsidized loan type (Loan Type: Subsidi Perusahaan / Porsi Karyawan, e.g. L03 70 : 30; UAT 09-12-2026): the salary
            // deducts only the employee share; the company share pays the rest of the installment (the balance still goes down by the
            // whole installment) and is kept as loanCo, as the Loan Subsidy of the old HRIS. Whole rupiah, the company share is the rest.
            // Only a loan saved before USER DECISION C (13-12-2026): a newer loan is already the employee part (LoanModule::own,
            // share null in PayrollData::loans), so it is never split twice.
            if (! empty($l['share']) && Q::pos($due)) {
                $sum = Q::add($l['share']['employee'], $l['share']['company']);
                $own = Q::round(Q::div(Q::mul($due, $l['share']['employee']), $sum));
                $x['loanCo'] = Q::add($x['loanCo'] ?? 0, Q::sub($due, $own));
                $due = $own;
            }
            $x['loan'] = Q::add($x['loan'], $due);
            // the slip shows the loans per salary item (D01 Pinjaman Perusahaan, D02 Pinjaman Koperasi), as the old HRIS
            if (! Q::zero($due)) {
                $x['loans'][$l['item'] ?? 'D01'] = Q::add($x['loans'][$l['item'] ?? 'D01'] ?? 0, $due);
            }
        }
        $fixed = $this->exceptions($e, $p, $x);
        $this->bpjs($e, $p, $x, $fixed);
        $x['rate'] = $this->data->tax->rate($x['cat'], $x['bruto']);
        $x['pph'] = Q::round(Q::pct($x['bruto'], $x['rate']));
        // a THR / Bonus of the month was taxed first; the monthly payroll finalizes the TER of the month on the salary and the THR together
        // and takes off the tax already withheld from the THR (the user, 05-12-2026)
        // a THR of the old HRIS (migrated) was taxed in its own run there and the salary kept its own TER (12-12-2026)
        $thr = $this->data->thr($e['id'], $p, false, false);
        if (Q::pos($thr['amount'])) {
            $all = Q::add($x['bruto'], $thr['amount']);
            $x['rate'] = $this->data->tax->rate($x['cat'], $all);
            $x['thrAmount'] = $thr['amount'];
            $x['thrTax'] = $thr['tax'];
            $x['terAll'] = Q::round(Q::pct($all, $x['rate']));
            $x['pph'] = Q::sub($x['terAll'], $thr['tax']);
        }
        // a THR with Payment Monthly is paid with this salary: its amount less the loan it paid (the user, 06-12-2026)
        $paid = $this->data->thrMonthly($e['id'], $p);
        if ($paid['parts'] !== []) {
            $x['thrPay'] = $paid['net'];
            $x['thrLoan'] = $paid['loan'];
            $x['thrParts'] = $paid['parts'];
        }
        if (isset($fixed['D04'])) {
            $x['pph'] = $fixed['D04'];
            $x['cnbPph'] = true;
        }
        $this->pay($x);
        $unit = match ($rules->policy['round']) {
            'Rp 100' => 100, 'Rp 1.000' => 1000, default => 1
        };
        $x['thp'] = $unit > 1 ? Q::mul(Q::round(Q::div($x['thp'], $unit)), $unit) : $x['thp'];

        return $x;
    }

    /**
     * A payment of Monthly Salary Terminated Employee (month after the resign month) pays only the items of the salary template
     * the employee had in the resign month (findings A2-29, 16-12-2026); without a template with items nothing is left out.
     *
     * @param  array<int, array{0:string, 1:mixed}>  $comp
     * @return array<int, array{0:string, 1:mixed}>
     */
    private function terminatedItems(array $e, string $p, array $comp): array
    {
        $resign = substr((string) ($e['resign'] ?? ''), 0, 10);
        if ($resign === '' || $resign >= $p.'-01' || ! $this->data->terminatedPay((int) $e['id'], $p)) {
            return $comp;
        }
        $items = TerminatedPay::items((int) $e['id'], $resign);

        return $items === null ? $comp : array_values(array_filter($comp, fn ($c) => in_array((string) $c[0], $items, true)));
    }

    /** @return array<int, array{0:string, 1:BigRational}> */
    private function items(array $e, string $p, array $plan): array
    {
        $rules = $this->data->rules;
        $factor = Q::add($plan['now'], $plan['carry']);
        $scheduled = $this->data->scheduled($e['id'], $p);
        // a scheduled deduction (e.g. cooperative savings) lowers the pay
        $comp = array_map(fn ($c) => $this->data->isDeduction($c[0]) && Q::pos($c[1]) ? [$c[0], $c[1]->negated()] : $c, array_values(array_filter($scheduled, fn ($c) => ! $this->data->isIndividual($c[0]))));
        foreach ($this->data->individual($e['id'], Rules::last($p)) as $code => $amount) {
            // an Editable item in a salary decision (the old HRIS) is paid every month too; an upload of the month (Other Income) replaces it
            $editable = strcasecmp((string) $this->data->item((string) $code, 'metode'), 'Editable') === 0 || $this->data->uploadReplaces((string) $code);
            // without the monthly uploads: an item paid by upload (Editable) is not in the month at all
            if ($this->noUploads && $this->nonWageUpload((string) $code)) {
                continue;
            }
            if (($editable || $code === $rules->ik) && $this->data->hasUpload($e['id'], $p, (string) $code)) {
                continue;
            }
            if (($this->data->isIndividual((string) $code) || $editable) && ! Q::zero($amount)) {
                $comp[] = [(string) $code, $this->data->isDeduction((string) $code) ? $amount->negated() : $amount];
            }
        }
        $out = [];
        $whole = $this->data->unprorated($p);
        // Salary by Schedule: the amount of the schedule is paid as it is, never prorated again (as the old HRIS; e.g. a schedule of
        // 3,225,806 for the last 20 days, or 20,000,000 from the first month after joining; the user, 08-12-2026)
        foreach ($scheduled as [$code]) {
            if (! $this->data->isIndividual($code)) {
                $whole[$code] = true;
            }
        }
        foreach ($comp as [$code, $amount]) {
            if ($code === $rules->tp || $code === $rules->ik) {
                $amount = Q::round($this->allowance($e, $code, (int) substr($p, 0, 4))[$p]['paid'] ?? 0);
            } elseif ($code === $rules->bpc) {
                continue;
            } elseif (isset($whole[$code]) && ! $this->data->isDeduction($code)) {
                // criteria with Prorate = No (e.g. Biaya Sparepart by schedule): the whole amount in a paid month (as the old HRIS)
                $amount = Q::pos($factor) ? $amount : Q::n(0);
            } elseif ($rules->policy['pr_comp'] !== 'Basic salary only' && $this->data->item($code) && ! $this->data->isDeduction($code)) {
                $amount = Q::round(Q::mul($amount, $factor));
            } else {
                $out[] = [$code, $amount];

                continue;
            }
            if (! Q::zero($amount)) {
                $out[] = [$code, $amount];
            }
        }
        if ((int) substr($p, 5, 2) === $this->data->leaveAllowanceMonth()) {
            $amount = Q::round($this->data->leaveAllowance($e, (int) substr($p, 0, 4) - 1)['amount']);
            if (Q::pos($amount)) {
                $out[] = [$rules->bpc, $amount];
            }
        }
        $out = $this->criteria($e, $p, $factor, $out);
        // an uploaded performance allowance replaces the calculated one
        $given = $e['foreign'] ? array_filter($scheduled, fn ($c) => $c[0] === $rules->tp) : [];
        if ($given || $this->data->hasUploadedAllowance($e['id'], $p)) {
            $out = array_filter($out, fn ($c) => $c[0] !== $rules->tp);
        }
        $sum = Q::add(0, ...array_column($given, 1));
        if (! Q::zero($sum) && ! $this->data->hasUploadedAllowance($e['id'], $p)) {
            $out[] = [$rules->tp, $sum];
        }

        return array_values($out);
    }

    /** The performance allowance of a year. @return array<string, array{normal:BigRational, paid:BigRational}> */
    public function allowance(array $e, string $code, int $year): array
    {
        $rules = $this->data->rules;
        $second = $code === $rules->ik;

        // an employee who came from another payroll (Non-staff to Staff, the user, 03-12-2026) has the right from the Start Date. Only
        // such an employee: one paid here between the join date and the Start Date (the Start Date of most employees is the end of
        // the probation) has the right from the join date (December 2026: I31 1.43x for employees of August whose Start Date was November)
        $from = $this->tpFrom($e, $year, $code);

        return $rules->allowance($year, $from, $e['resign'],
            fn (string $p) => $this->data->allowanceBase($e, $code, $p),
            fn (string $p) => $this->data->allowanceRate($e, $p, $second ? 'ik' : 'tp'),
            fn (string $p) => $rules->warning($this->warningsOf($e['id'], $code), $p));
    }

    /**
     * The posted warning letters that deduct salary item $code. A level with its own Deducted Salary Items (Disciplinary Setup, the
     * user, 16-12-2026) deducts only those items; a level without them keeps the Payroll Policy: the performance allowance, and the
     * second item unless the policy says "First item only" (as before).
     */
    private function warningsOf(int $id, string $code): array
    {
        $rules = $this->data->rules;

        return array_values(array_filter($this->data->warnings($id), fn ($v) => ! empty($v['items'])
            ? in_array($code, $v['items'], true)
            : ! ($code === $rules->ik && $rules->policy['sp_apply'] === 'First item only')));
    }

    /**
     * A warning letter whose level deducts other salary items than the performance allowance (e.g. the basic salary, or allowance A +
     * B): the amount of the month of such an item is lowered by the deduction % of the letter, in the months of the deduction (the
     * same months as the performance allowance). The performance allowance itself stays in allowance().
     */
    private function warningCut(array $e, string $p, array &$x): void
    {
        $rules = $this->data->rules;
        if (! array_filter($this->data->warnings($e['id']), fn ($v) => ! empty($v['items']))) {
            return;
        }
        $basic = config('hris.basic_items');
        $lower = fn (array $letters, BigRational $amount) => Q::sub($amount, Q::round(Q::pct($amount, Q::max(0, Q::min(100, $rules->warning($letters, $p))))));
        // the basic salary: a level that lists one of the basic salary items (I01 / GP / KG003)
        $letters = array_values(array_filter($this->data->warnings($e['id']), fn ($v) => array_intersect($basic, $v['items'] ?? []) !== []));
        if ($letters && Q::pos($x['basic'])) {
            $x['basic'] = $lower($letters, $x['basic']);
        }
        foreach ($x['comp'] as $i => [$code, $amount]) {
            if (! in_array($code, [$rules->tp, $rules->ik], true) && ! in_array($code, $basic, true) && Q::pos($amount) && ! $this->data->isDeduction((string) $code)) {
                $x['comp'][$i][1] = $lower(array_values(array_filter($this->data->warnings($e['id']), fn ($v) => in_array((string) $code, $v['items'] ?? [], true))), $amount);
            }
        }
    }

    /**
     * The first day of the right to the performance allowance: the effective date of the first salary decision (New Employee SK,
     * Individual Salary Changes, PCN) or schedule that gives the item, never before the join date; not the Start Date (the user,
     * 13-12-2026: "TP tdk boleh dari start date tp sesuai dengan SK Gaji / Tanggal efektif Individual Salary Changes").
     */
    public function tpFrom(array $e, int $year, ?string $code = null): ?string
    {
        $code ??= $this->data->rules->tp;
        $first = $this->data->firstGiven((int) $e['id'], $code);
        $from = max((string) $e['join'], (string) $first);

        return $from ?: null;
    }

    /** The fixed income of a month besides the basic salary, with the full performance allowance (a base of THR). */
    public function fixedAllowances(array $e, string $p): BigRational
    {
        $sum = Q::n(0);
        $special = [$this->data->rules->tp, $this->data->rules->ik];
        foreach ($this->calculate($e['id'], $p)['comp'] as [$code, $amount]) {
            $system = (string) $this->data->item($code, 'sistem') !== '' && $code !== 'I52';
            if (Q::pos($amount) && ! $system && ! in_array($code, $special, true) && ! $this->data->isDeduction($code) && strcasecmp((string) $this->data->item($code, 'metode'), 'Editable') !== 0 && ! $this->data->uploadReplaces($code)) {
                $sum = Q::add($sum, $amount);
            }
        }

        return Q::add($sum, ...array_map(fn ($code) => $this->data->allowanceBase($e, $code, $p), $special));
    }

    /** Salary by Criteria: the amount of the combination of this employee, unless the employee already has the item. */
    /**
     * The items by criteria of a job that is not an employee yet (a new hire before Post), for a full month: the same rule
     * as the payroll. $job has company, location, department, title, level, type; $items the items of the salary template.
     *
     * @return array<string, BigRational>
     */
    public function criteriaOfJob(array $job, array $items, string $p): array
    {
        $e = array_map('strval', $job) + ['company' => '', 'location' => '', 'payroll_location' => '', 'department' => '', 'title' => '', 'level' => '', 'type' => ''];
        $e['items'] = $items;
        $e['grade'] = mb_strtoupper(mb_substr($e['level'], 0, 1));
        $e['location_group'] = (string) ($this->data->master('/lokasi', $e['location'])['kode_lokasi_grup'] ?? '');
        $e['payroll_location_group'] = (string) ($this->data->master('/lokasi', $e['payroll_location'])['kode_lokasi_grup'] ?? '');
        $out = [];
        foreach ($this->criteria($e, $p, Q::n(1), []) as [$code, $amount]) {
            $out[(string) $code] = $amount;
        }

        return $out;
    }

    /**
     * The amounts that Salary by Criteria maps to a job, also of the items paid from the salary decision (those are paid at
     * the amount of the salary decision; the mapping says what the job gets). A PCN shows them before and after (UAT 09-12-2026).
     * $job has company, location, payroll_location, department, title, level, type and poh. @return array<string, BigRational> 0 = not mapped
     */
    public function criteriaMapped(array $job, string $p): array
    {
        $e = array_map('strval', $job) + ['company' => '', 'location' => '', 'payroll_location' => '', 'department' => '', 'title' => '', 'level' => '', 'type' => ''];
        $e['grade'] = mb_strtoupper(mb_substr($e['level'], 0, 1));
        $e['location_group'] = (string) ($this->data->master('/lokasi', $e['location'])['kode_lokasi_grup'] ?? '');
        $e['payroll_location_group'] = (string) ($this->data->master('/lokasi', $e['payroll_location'])['kode_lokasi_grup'] ?? '');
        $e += $this->data->placeOf($e);
        $out = [];
        foreach ($this->data->criteria($p) as $h) {
            if (! $h['by']) {
                continue;
            }
            $a = ! empty($h['away']) && ! $e['away'] ? null : self::criteriaAmount($h, array_map(fn (string $k) => (string) ($e[$k] ?? ''), $h['by']));
            $out[$h['code']] = $a ?? Q::n(0);
        }

        return $out;
    }

    private function criteria(array $e, string $p, BigRational $factor, array $comp): array
    {
        $have = array_flip(array_column($comp, 0));
        $e += $this->data->placeOf($e);
        foreach ($this->data->criteria($p) as $h) {
            if (! $h['sk'] && ! empty($h['away']) && ! $e['away']) {
                continue;
            }
            if (isset($have[$h['code']]) || (! $h['sk'] && $e['items'] && ! in_array($h['code'], $e['items'], true)) || ! $h['by']) {
                continue;
            }
            // an upload of the month (Other Income) replaces the item of the salary decision
            if ($h['sk'] && isset($e['id']) && $this->data->hasUpload((int) $e['id'], $p, $h['code'])) {
                continue;
            }
            // Paid from Salary Decision = Yes (the old HRIS): the item of the latest salary decision is paid at its amount; not in it or 0 = not paid
            $amount = $h['sk'] ? ($sk ??= ($e['id'] ?? null) ? $this->data->individual((int) $e['id'], Rules::last($p)) : [])[$h['code']] ?? null
                : self::criteriaAmount($h, array_map(fn (string $k) => (string) ($e[$k] ?? ''), $h['by']));
            if ($amount === null || Q::zero($amount)) {
                continue;
            }
            $amount = $h['full'] ? (Q::pos($factor) ? $amount : Q::n(0)) : Q::round(Q::mul($amount, $factor));
            if (! Q::zero($amount)) {
                $comp[] = [$h['code'], $amount];
                $have[$h['code']] = true;
            }
        }

        return $comp;
    }

    /**
     * The amount of a Salary by Criteria with Schedule = Yes for employee $e (PayrollData::employee) in month $p, or null when
     * the criteria give the employee nothing (e.g. the spare part of a motorcycle loan only for the mapped grades and places).
     */
    public function scheduleCriteriaAmount(array $e, string $code, string $p): ?BigRational
    {
        $e += $this->data->placeOf($e);
        foreach ($this->data->scheduleCriteria($p) as $h) {
            if ($h['code'] !== $code || ! $h['by'] || (! empty($h['away']) && ! $e['away'])) {
                continue;
            }
            $a = self::criteriaAmount($h, array_map(fn (string $k) => (string) ($e[$k] ?? ''), $h['by']));
            if ($a !== null && Q::pos($a)) {
                return $a;
            }
        }

        return null;
    }

    /**
     * The amount for the values of the employee. A value written as (NULL) means any value (the old HRIS, e.g. Tunjangan Acting:
     * any position, or a set position): the row with the most own values wins.
     */
    private static function criteriaAmount(array $h, array $vals): ?BigRational
    {
        $n = count($vals);
        $best = null;
        $bestOwn = -1;
        for ($mask = 0; $mask < (1 << $n); $mask++) {
            $v = $vals;
            $own = $n;
            for ($i = 0; $i < $n; $i++) {
                if ($mask & (1 << $i)) {
                    $v[$i] = '(NULL)';
                    $own--;
                }
            }
            $a = $h['amounts'][implode(';', $v)] ?? null;
            if ($a !== null && $own > $bestOwn) {
                $best = $a;
                $bestOwn = $own;
            }
        }

        return $best;
    }

    /** C&B exceptions. @return array<string, BigRational> the fixed amounts of calculated items */
    private function exceptions(array $e, string $p, array &$x): array
    {
        $fixed = [];
        $names = [];
        foreach ($this->data->exceptions($e['id'], $p) as $r) {
            $names[] = $r['code'].' '.$r['type'];
            if ($this->cnbOwn($p, $x, $r)) {
                continue;
            }
            $amount = $r['type'] === 'Not paid' ? Q::n(0) : Q::n($r['amount']);
            if (in_array($r['code'], self::CALCULATED, true)) {
                $fixed[$r['code']] = $amount;
            } elseif ($r['code'] === 'I01') {
                $x['basic'] = $amount;
            } else {
                $x['comp'] = array_values(array_filter($x['comp'], fn ($c) => $c[0] !== $r['code']));
                if ($r['type'] === 'Fixed amount' && ! Q::zero($amount)) {
                    $x['comp'][] = [$r['code'], $this->data->isDeduction($r['code']) ? $amount->negated() : $amount];
                }
            }
        }
        if ($names) {
            $this->totals($x);
            $x['cnb'] = $names;
        }

        return $fixed;
    }

    /**
     * C&B Diary Prorate (the user, 16/17-12-2026; CnbDiary): an item of Salary by Criteria with Prorate = Yes in a month the record
     * covers only in part gets the days on each side: the current amount for the days outside, the C&B Diary amount for the
     * days inside (the basis of the Payroll Policy). True when the record is done here.
     */
    private function cnbOwn(string $p, array &$x, array $r): bool
    {
        $code = (string) ($r['code'] ?? '');
        $method = (string) $this->data->item($code, 'metode');
        if (($r['prorate'] ?? '') !== 'Yes' || $method !== CnbDiary::CRITERIA || in_array($code, self::CALCULATED, true) || $code === 'I01') {
            return false;
        }
        $to = substr((string) ($r['to'] ?? ''), 0, 10);
        $in = $this->data->rules->share(substr((string) $r['from'], 0, 10), $to === '' ? null : $to, $p);
        if (Q::cmp($in, 1) >= 0) {
            return false;
        }
        $now = Q::add(0, ...array_map(fn ($c) => $c[1], array_values(array_filter($x['comp'], fn ($c) => $c[0] === $code))));
        $cnb = $r['type'] === 'Fixed amount' ? Q::n(($r['amount'] ?? '') === '' ? 0 : $r['amount']) : Q::n(0);
        $cnb = $this->data->isDeduction($code) ? $cnb->negated() : $cnb;
        $amount = Q::round(Q::add(Q::mul($now, Q::sub(1, $in)), Q::mul($cnb, $in)));
        $x['comp'] = array_values(array_filter($x['comp'], fn ($c) => $c[0] !== $code));
        if (! Q::zero($amount)) {
            $x['comp'][] = [$code, $amount];
        }

        return true;
    }

    /**
     * The JP wage cap of month $p (the user, 10-12-2026): the BPJS TK Template field "JP Wage Cap by Start Month"
     * (jp_cap_hist, "2025-03=10547400; 2026-03=11086300") gives the cap from each start month, as the government changes it
     * every March; the last start on or before $p counts. Before the first start, or when empty: the JP Wage Cap
     * (maks_gaji_jp), else 11,086,300.
     */
    public static function jpCap(array $t, string $p): BigRational
    {
        $best = null;
        foreach (self::jpCaps((string) ($t['jp_cap_hist'] ?? '')) as $from => $amount) {
            if ($from <= $p) {
                $best = $amount;
            }
        }

        return $best !== null ? Q::n($best) : (Q::zero($t['maks_gaji_jp'] ?? 0) ? Q::n(11086300) : Q::n($t['maks_gaji_jp']));
    }

    /** @return array<string, string> start month => cap, sorted; a part not in the form YYYY-MM=amount is left out (the master refuses it) */
    public static function jpCaps(string $text): array
    {
        $out = [];
        foreach (preg_split('/[;\r\n]+/', $text) as $part) {
            if (preg_match('/^\s*(\d{4}-(?:0[1-9]|1[0-2]))\s*=\s*(\d+)\s*$/', $part, $m)) {
                $out[$m[1]] = $m[2];
            }
        }
        ksort($out);

        return $out;
    }

    private function bpjs(array $e, string $p, array &$x, array $fixed): void
    {
        $tk = $this->data->employment($e['id'], $p);
        $kes = $this->data->health($e['id'], $p);
        $t = $tk['template'];
        $k = $kes['template'];
        $in = array_filter($x['comp'], fn ($c) => $this->isIncome($c));
        $sum = fn (array $rows) => Q::add(0, ...array_column($rows, 1));
        $extra = $sum(array_filter($in, fn ($c) => $this->data->item($c[0], 'bpjs_base') === 'Yes'));
        // BPJS Kesehatan base of a salary item (the user, 10-12-2026): empty or "Same as BPJS base" = the BPJS base;
        // Yes / No only for BPJS Kesehatan (e.g. I07 Rapel: BPJS TK yes, BPJS Kesehatan no, as the old HRIS)
        $kesExtra = $sum(array_filter($in, function ($c) {
            $k = (string) $this->data->item($c[0], 'bpjs_kes_base');

            return (in_array($k, ['Yes', 'No'], true) ? $k : $this->data->item($c[0], 'bpjs_base')) === 'Yes';
        }));
        $base = Q::round(Q::add($x['basic'], $extra));
        // the BPJS TK formula of the setting: Job Level = a set wage per job level; Highest UMP vs Salary = the salary, at least the minimum wage; Minimum Wage (UMK) = the minimum wage
        $formula = (string) ($t['formula'] ?? '');
        $levels = [];
        foreach (preg_split('/[;,]/', (string) ($t['level_base'] ?? '')) as $pair) {
            [$lvl, $amt] = array_map('trim', explode('=', $pair, 2)) + [1 => ''];
            $levels[$lvl] = $amt;
        }
        if (strcasecmp($formula, 'Job Level') === 0 && is_numeric($levels[(string) ($e['level'] ?? '')] ?? null)) {
            $base = Q::n($levels[(string) $e['level']]);
        } elseif (strcasecmp($formula, 'Highest UMP vs Salary') === 0 && Q::pos($base)) {
            $base = Q::max($base, $this->data->minimumWage($e['payroll_location'], $p));
        } elseif (strcasecmp($formula, 'Minimum Wage (UMK)') === 0 && Q::pos($base)) {
            // always the minimum wage of the payroll location, also when the salary is higher, as in Blue (the user, 10-12-2026);
            // without a minimum wage for the location the salary stays the base
            $umk = $this->data->minimumWage($e['payroll_location'], $p);
            $base = Q::pos($umk) ? $umk : $base;
        }
        $base = Q::pos($base) ? Q::max($base, $t['min_gaji'] ?? 0) : Q::n(0);
        $premi = Q::n($k['premi_maks'] ?? 0);
        $max = Q::pos($premi) && Q::cmp($premi, 1000000000) < 0 ? $premi : Q::n(12000000);
        // health: the whole salary of the month, not only the days worked
        $full = Q::round(Q::add(Q::zero($e['basic']) ? $x['basic'] : $e['basic'], $kesExtra));
        $kb = Q::n(0);
        if (! Q::zero($base)) {
            $wage = ($k['tipe_bpjs'] ?? '') === 'by UMR' ? $this->data->minimumWage($e['payroll_location'], $p) : Q::n(0);
            $kb = ($k['tipe_bpjs'] ?? '') === 'by UMR' ? (Q::zero($wage) ? $full : $wage) : Q::min($max, $full);
        }
        $cap = $this->data->jpWageCap($p) ?? self::jpCap($t, $p);
        // the pension contribution stops after the month of the pension age
        $old = $e['birth'] && Rules::months($e['birth'], $p) > ((int) ($t['maks_umur_jp'] ?? 0) ?: 59) * 12;
        // the pension program is only for Indonesian citizens: a foreign worker (TKA) or another nationality pays no JP (the user, 04-12-2026),
        // unless the BPJS TK setting "JP for Foreign Workers (TKA)" is Paid (a setting, in case the government asks for it; the user, 04-12-2026)
        $foreign = ($t['jp_tka'] ?? 'Not paid') !== 'Paid'
            && ($e['foreign'] || ($e['nationality'] !== '' && ! in_array(strtoupper($e['nationality']), ['ID', 'IDN', 'WNI', 'INA'], true)));
        $jb = $old || $foreign ? Q::n(0) : Q::min($base, $cap);
        $part = fn (BigRational $of, array $from, string $key) => Q::round(Q::pct($of, $from[$key] ?? 0));
        $b = ['base' => $base, 'kb' => $kb, 'jb' => $jb, 'jkk' => $part($base, $t, 'jkk'), 'jkm' => $part($base, $t, 'jk'), 'jhtC' => $part($base, $t, 'jht_p'), 'jhtE' => $part($base, $t, 'jht_tk'),
            'jpC' => $part($jb, $t, 'jp_p'), 'jpE' => $part($jb, $t, 'jp_tk'), 'kesC' => $part($kb, $k, 'perusahaan'), 'kesE' => $part($kb, $k, 'karyawan')];
        // paid after leaving: no BPJS
        $gone = $e['resign'] && $e['resign'] < Rules::first($this->month);
        if ($gone || ! $tk['member']) {
            $b = array_merge($b, array_fill_keys(['jkk', 'jkm', 'jhtC', 'jhtE', 'jpC', 'jpE'], Q::n(0)));
        }
        if ($gone || ! $kes['member']) {
            $b = array_merge($b, array_fill_keys(['kesC', 'kesE'], Q::n(0)));
        }
        foreach (['D03' => ['jhtE', 'jhtC'], 'D08' => ['jpE', 'jpC']] as $code => [$own, $company]) {
            if (isset($fixed[$code])) {
                $b[$own] = $fixed[$code];
                $b[$company] = Q::zero($fixed[$code]) ? Q::n(0) : $b[$company];
            }
        }
        if (isset($fixed['I56'])) {
            $b['jkk'] = $fixed['I56'];
            $b['jkm'] = Q::n(0);
        }
        if ((isset($fixed['D06']) || isset($fixed['I59'])) && Q::zero($fixed['D06'] ?? 0) && Q::zero($fixed['I59'] ?? 0)) {
            $b['kesE'] = $b['kesC'] = Q::n(0);
        }
        // BPJS Kesehatan additional members (UAT 09-12-2026, as the old HRIS): each member in force in the month adds the
        // "Additional member (%)" of the template (default 1) of the same base and ceiling as the employee share. The employee
        // pays it (no company share). It goes to the "Additional member item" of the template; empty = with the employee share (D06).
        $n = Q::zero($b['kesE']) ? 0 : $this->data->healthFamily($e['id'], $p);
        if ($n > 0) {
            $pct = is_numeric($k['tambahan_pct'] ?? null) ? $k['tambahan_pct'] : 1;
            $fam = Q::round(Q::pct($kb, Q::mul($pct, $n)));
            $item = strtoupper(trim((string) ($k['tambahan_item'] ?? ''))) ?: 'D06';
            $x['kesFam'] = ['n' => $n, 'pct' => (string) $pct, 'amount' => Q::text($fam), 'item' => $item];
            if ($item === 'D06') {
                $b['kesE'] = Q::add($b['kesE'], $fam);
            } elseif (Q::pos($fam)) {
                $x['comp'][] = [$item, $fam->negated()];
                $this->totals($x);
            }
        }
        $x['kesE'] = $b['kesE'];
        $x['kesC'] = $b['kesC'];
        $x['tkE'] = Q::add($b['jhtE'], $b['jpE']);
        $x['tkC'] = Q::add($b['jkk'], $b['jkm'], $b['jhtC'], $b['jpC']);
        $x['tk'] = $b;
        // the taxable items of the PPh Template when it lists them, otherwise the PPh 21 setting of each salary item
        $taxed = $this->data->taxItems($e['id'], $p);
        $x['nonTax'] = $sum(array_filter($in, fn ($c) => $taxed !== null ? ! isset($taxed[strtoupper((string) $c[0])]) && (string) $c[0] !== 'I52' : $this->data->item($c[0], 'pph21') === 'Not taxable'));
        $less = $sum(array_filter($x['comp'], fn ($c) => Q::cmp($c[1], 0) < 0 && $this->data->isDeduction($c[0])
            && ($taxed !== null ? isset($taxed[strtoupper((string) $c[0])]) : $this->data->item($c[0], 'pph21') === 'Reduces taxable income')))->negated();
        if ($taxed !== null && ! isset($taxed['I01'])) {
            $x['nonTax'] = Q::add($x['nonTax'], $x['basic']);
        }
        $x['bruto'] = $taxed === [] ? Q::n(0) : Q::add(Q::max(0, Q::sub($x['gross'], $x['nonTax'], $less)), $b['kesC'], $b['jkk'], $b['jkm']);
    }

    /**
     * An income of the slip: a positive amount, or a negative amount of an Income item (e.g. I07 Rapel (+) -641.060 to take back
     * an overpayment), which lowers the gross, the BPJS base and the bruto like in the old HRIS (2026060736, the user 12-12-2026).
     */
    private function isIncome(array $c): bool
    {
        return Q::pos($c[1]) || (Q::cmp($c[1], 0) < 0 && $this->data->item((string) $c[0], 'iod') === 'Income');
    }

    private function totals(array &$x): void
    {
        $x['allow'] = Q::add(0, ...array_column(array_filter($x['comp'], fn ($c) => $this->isIncome($c)), 1));
        // shown on the slip as a negative income, as the old HRIS
        $x['minusIncome'] = array_values(array_unique(array_map(fn ($c) => (string) $c[0], array_filter($x['comp'], fn ($c) => Q::cmp($c[1], 0) < 0 && $this->isIncome($c)))));
        $x['ded'] = Q::add(0, ...array_column(array_filter($x['comp'], fn ($c) => ! $this->isIncome($c)), 1))->negated();
        $x['gross'] = Q::add($x['basic'], $x['allow']);
    }

    private function pay(array &$x): void
    {
        $x['thp'] = Q::add(Q::sub($x['gross'], $x['kesE'], $x['tkE'], $x['dt'] ? 0 : $x['pph'], $x['loan'], $x['ded']), $x['thrPay'] ?? 0);
        // an item with THP = No stays in the gross / deductions and the tax, but does not add to or subtract from the take home pay
        // (the user, 14-12-2026); the amounts of the slip are signed: an income is added back out, a deduction is given back
        $out = array_filter($x['comp'] ?? [], fn ($c) => ! $this->data->inThp((string) $c[0]));
        if ($out) {
            $x['notThp'] = Q::add(0, ...array_column($out, 1));
            $x['thp'] = Q::sub($x['thp'], $x['notThp']);
        }
    }

    /**
     * Attendance Penalty: per row the days x the rate per day: Fixed amount per day, or the amount of the base item for the
     * employee (the basic salary or an item of the salary package of the month) / the divisor of the Payroll Policy (default 25).
     *
     * @return array<int, array{0:string, 1:BigRational}> positive amounts
     */
    private function penalties(array $e, string $p): array
    {
        $out = [];
        $pack = null;
        foreach ($this->data->unpaidDays($e, $p) as $u) {
            $r = $u['row'];
            if ($r['basis'] === \App\Http\Controllers\Hris\AttendancePenaltyController::FIXED) {
                $rate = Q::n($r['amount'] ?? 0);
            } else {
                $base = (string) $r['base_item_code'];
                if (in_array($base, config('hris.basic_items'), true)) {
                    $amount = Q::n($e['basic']);
                } else {
                    if ($pack === null) {
                        $pack = [];
                        foreach ($this->package((int) $e['id'], $p)['items'] as [$c, $a]) {
                            $pack[(string) $c] = Q::n($a)->abs();
                        }
                    }
                    $amount = $pack[$base] ?? Q::n(0);
                }
                // the same divisor for every employee (Payroll Policy, default 25), not the working days (re-UAT 14-12-2026)
                $rate = Q::div($amount, \App\Http\Controllers\Hris\AttendancePenaltyController::divisor());
            }
            $amount = Q::round(Q::mul($rate, $u['days']));
            if (Q::pos($amount)) {
                $out[] = [(string) $r['item_code'], $amount];
            }
        }

        return $out;
    }

    /** December, the resign month and the last month before a move to another company: the tax of the year minus what was already paid. */
    private function withFinalTax(array $e, string $p, array $x): array
    {
        $year = substr($p, 0, 4);
        $m = (int) substr($p, 5, 2);
        $leaving = $this->data->termination($e['id'], $year);
        // the tax period ends in the resign month, or later when the PPh 21 Template of the employee ends later (taxEnd)
        $resignMonth = $this->data->taxEnd($e);
        if ($resignMonth !== '' && $resignMonth < $p && $this->data->terminatedPay($e['id'], $p)) {
            return $this->afterLeaving($e, $p, $x, $resignMonth, (bool) ($leaving['death'] ?? false));
        }
        $resigned = ($e['resign'] ? $resignMonth : substr((string) ($leaving['date'] ?? ''), 0, 7)) === $p;
        // a termination known when this month is processed, with the resign month before it and no salary from the resign month on (joined
        // after the cut-off of the resign month, first paid now): this month ends the tax period and is final. A month already processed
        // with TER before the termination was known goes through PPh21 Final instead (the user, 15-12-2026)
        if (! $resigned && $resignMonth !== '' && $resignMonth < $p && substr($resignMonth, 0, 4) === $year && $leaving !== null && $this->noSalarySince($e, $resignMonth, $p)) {
            $resigned = true;
        }
        // a move to another company in the group ends the tax period at the old one, which gives the final tax (as the old HRIS; the user, 08-12-2026)
        // and a change of KPP at the same company: the month before it is final for the old KPP (USER DECISION B, 13-12-2026)
        $end = $m !== 12 && ! $resigned ? $this->data->periodEnd($e['id'], $p) : null;
        $moving = $end !== null;
        if ($m !== 12 && ! $resigned && ! $moving) {
            return $x;
        }
        $first = $this->taxFirst($e, $p);
        $months = [];
        for ($k = $first; $k < $m; $k++) {
            $months[] = $this->paidMonth($e, sprintf('%s-%02d', $year, $k), null);
        }
        $months[] = $this->paidMonth($e, $p, $x);
        $reason = $resigned ? (($leaving['death'] ?? false) ? 'Death' : 'Resign') : ($end ?? 'December');
        // the neto and PPh 21 of the previous employer (Last SPT) count for the year (as the old HRIS; the user, 11-12-2026)
        $spt = $this->data->lastSpt($e['id']);
        $f = $this->data->tax->yearly($months, $this->data->taxMonths($e, (int) $year, $first, $m, array_column($months, 'bruto')), $x['ptkp'], $reason, $spt['net'], $spt['tax']);
        // the THR of this month already paid its own tax: it is taken off the last tax like the tax of the other months (as Blue; the user, 04-12-2026)
        $thrTax = $this->data->thr($e['id'], $p, false, false)['tax'];
        if (! Q::zero($thrTax)) {
            $f['terPaid'] = Q::add($f['terPaid'], $thrTax);
            $f['last'] = Q::sub($f['last'], $thrTax);
            $f['refund'] = Q::cmp($f['last'], 0) < 0;
            $f['thrTax'] = $thrTax;
        }
        $x['terMonthly'] = $x['pph'];
        $x['pph'] = $f['last'];
        $x['final'] = ['reason' => $reason] + $f;
        $this->pay($x);

        return $x;
    }

    /**
     * Monthly Salary Terminated Employee (the user, 12-12-2026): a payment after the resign month is taxed by taxing the year again.
     * The tax period stays from the first month to the resign month (no month more for the job cost, the 1721-A1 is corrected);
     * this payment, and the earlier ones after leaving, are income of the resign month. The PPh 21 of the payment is the tax of
     * the year less everything withheld (the months as posted with the final tax, earlier payments after leaving, THR).
     */
    private function afterLeaving(array $e, string $p, array $x, string $resign, bool $death): array
    {
        $year = substr($p, 0, 4);
        $after = Q::n($x['bruto']);
        $withheld = Q::n(0);
        if (substr($resign, 0, 4) !== $year) {
            // paid in the next year (resign Nov/Dec, paid Jan/Feb): still a correction (Pembetulan) of the 1721-A1 of the resign year
            // (the user, O-21 17-12-2026); the payments of this year before $p count too, and the resign year is read on its own
            for ($k = 1; $k < (int) substr($p, 5, 2); $k++) {
                [$after, $withheld] = $this->paidAfter((int) $e['id'], sprintf('%s-%02d', $year, $k), $after, $withheld);
            }
            $old = new self(app(PayrollData::class)->load([(int) $e['id']], substr($resign, 0, 4)));
            $final = $old->resignFinal(null, (int) $e['id'], $resign, $after, $withheld, null, null);
        } else {
            $final = $this->resignFinal($e, (int) $e['id'], $resign, $after, $withheld, $p, $death);
        }
        $x['terMonthly'] = $x['pph'];
        // the difference of the final tax (kurang bayar +, lebih bayar -) is the PPh 21 (D04) of this payment: it lowers or raises the THP (O-22)
        $x['pph'] = $final['last'];
        $x['final'] = $final;
        $this->pay($x);

        return $x;
    }

    /** The posted salary and THR of month $q after leaving, added to the income and the tax withheld after the resign month. */
    private function paidAfter(int $id, string $q, BigRational $after, BigRational $withheld): array
    {
        $r = $this->data->posted($id, $q);
        $thr = $this->data->thr($id, $q, true, false);

        return [Q::add($after, $r['bruto'] ?? 0, $thr['amount']), Q::add($withheld, $r['pph'] ?? 0, $thr['tax'])];
    }

    /**
     * The final tax of the resign year again (Monthly Salary Terminated Employee): the months from the first month to the resign month
     * $resign (Y-m) as paid, and $after (paid after leaving, this payment included) as income of the resign month; $withheld and the
     * months of the resign year after it up to the month before $p (null: up to December) count as withheld. The data of this engine must
     * hold the resign year. $e null: the employee of the resign month.
     */
    public function resignFinal(?array $e, int $id, string $resign, BigRational $after, BigRational $withheld, ?string $p, ?bool $death): array
    {
        $year = substr($resign, 0, 4);
        $before = $this->month;
        $this->month = $this->month !== '' ? $this->month : $resign;
        try {
            $e ??= $this->data->employee($id, $resign);
            $death ??= (bool) ($this->data->termination($id, $year)['death'] ?? false);
            $first = $this->taxFirst($e, $resign);
            $last = (int) substr($resign, 5, 2);
            $months = [];
            for ($k = $first; $k <= $last; $k++) {
                $months[] = $this->paidMonth($e, sprintf('%s-%02d', $year, $k), null);
            }
            $to = $p !== null && substr($p, 0, 4) === $year ? (int) substr($p, 5, 2) : 13;
            for ($k = $last + 1; $k < $to; $k++) {
                [$after, $withheld] = $this->paidAfter($id, sprintf('%s-%02d', $year, $k), $after, $withheld);
            }
            $count = $this->data->taxMonths($e, (int) $year, $first, $last, array_column($months, 'bruto'));
            // the payment is the last row (yearly counts the tax of every row before it as withheld)
            $n = count($months) - 1;
            $months[$n]['ter'] = Q::add($months[$n]['ter'], $withheld);
            $months[] = ['bruto' => $after, 'iur' => Q::n(0), 'ter' => Q::n(0)];
            $spt = $this->data->lastSpt($id);
            $f = $this->data->tax->yearly($months, $count, $this->data->taxStatus($id, $resign), $death ? 'Death' : 'Resign', $spt['net'], $spt['tax']);

            return ['reason' => $death ? 'Death' : 'Resign', 'refinal' => true, 'from' => sprintf('%s-%02d', $year, $first), 'to' => $resign] + $f;
        } finally {
            $this->month = $before;
        }
    }

    /**
     * The first month of the tax year at this company: the join month (or January), an earlier month of the PPh-21 Income
     * Master (the user, 11-12-2026), and after a transfer to another company the month of the transfer.
     */
    private function taxFirst(array $e, string $p): int
    {
        $year = substr($p, 0, 4);
        $first = str_starts_with((string) $e['join'], $year) ? (int) substr($e['join'], 5, 2) : 1;
        $first = min($first, $this->data->incomeFirst($e['id']) ?? 12);

        return max($first, $this->data->companyMonth($e['id'], $p) ?? 1);
    }

    /** A month of the Approved PPh-21 Income Master, taxed like a payroll month; null when there is none. */
    public function incomeMonth(array $e, string $p): ?array
    {
        $m = $this->data->income($e['id'], $p);

        return $m === null ? null : IncomeMaster::month($this->data->tax, $this->data->taxStatus($e['id'], $p), $m);
    }

    /**
     * A month for the yearly tax: as posted; otherwise the PPh-21 Income Master of the month; otherwise nothing when the salary
     * of the month is posted for others but not for this employee (not paid that month: 2026020193, the user 12-12-2026);
     * otherwise as the last posted month of the year; otherwise calculated now.
     */
    /** No processed or posted salary of the employee in the months from $from up to the month before $p. */
    private function noSalarySince(array $e, string $from, string $p): bool
    {
        for ($k = $from; $k < $p; $k = (new \DateTimeImmutable($k.'-01'))->modify('+1 month')->format('Y-m')) {
            if ($this->data->posted((int) $e['id'], $k) !== null) {
                return false;
            }
        }

        return true;
    }

    private function paidMonth(array $e, string $p, ?array $now): array
    {
        // Link to Payroll = No: a month of the Income Master counts from it, not from the payroll (the user, B4 14-12-2026)
        $linked = $this->data->incomeReplacesPayroll((int) $e['id'], $p) ? $this->incomeMonth($e, $p) : null;
        $posted = $now === null ? $this->data->posted($e['id'], $p) : null;
        if ($now === null && $posted === null && $this->data->monthPosted($p) && $this->incomeMonth($e, $p) === null) {
            $posted = ['bruto' => 0, 'tkE' => 0, 'pph' => 0];
        }
        // a month back-paid in the run month has no income of its own (backPay): its salary is in the run month
        if ($now === null && $posted === null && isset($this->backPaid[$p])) {
            $posted = ['bruto' => 0, 'tkE' => 0, 'pph' => 0];
        }
        $c = $linked ?? $now ?? $posted ?? ($now === null ? $this->incomeMonth($e, $p) : null) ?? $this->data->lastPosted($e['id'], $p) ?? $this->monthly($e, $p);
        // a THR / Bonus of the old HRIS (migrated) is already in the salary slip of its month there: counted once (the user's colleague, 12-12-2026)
        $thr = $this->data->thr($e['id'], $p, $posted !== null, false);

        return ['bruto' => Q::add($c['bruto'], $thr['amount']), 'iur' => Q::n($c['tkE']), 'ter' => Q::add($c['pph'], $thr['tax'])];
    }

    private function withGrossUp(array $e, string $p, array $x): array
    {
        $method = $this->data->taxMethod($e['id'], $p);
        $up = fn (string $m) => $m === 'Gross Up' || $m === 'Mix';
        if (! isset($x['final'])) {
            if (! $up($method)) {
                return $x;
            }
            [$g, $n] = $this->split($e['id'], $p, $x, $method);
            $r = $this->data->tax->grossUpMonth($x['ptkp'], $g, $n);
            $this->addAllowance($x, $r['X']);
            $x['pph'] = $r['tG'];
            $x['rate'] = Q::round($r['rate'], 2);
            $x['gu'] = ['m' => $method] + $r;
            $this->pay($x);

            return $x;
        }
        // the last month: only when a month of this year had a gross-up
        $year = substr($p, 0, 4);
        $m = (int) substr($p, 5, 2);
        $first = $this->taxFirst($e, $p);
        $any = $up($method);
        $rows = [];
        for ($k = $first; $k < $m; $k++) {
            $q = sprintf('%s-%02d', $year, $k);
            $c = $this->data->posted($e['id'], $q) ?? (isset($this->backPaid[$q]) ? ['bruto' => 0, 'tkE' => 0, 'pph' => 0] : null) ?? $this->incomeMonth($e, $q) ?? $this->calculate($e['id'], $q);
            $gu = $c['gu'] ?? null;
            $any = $any || $gu;
            $thr = $this->data->thr($e['id'], $q, false, false);
            // THR and bonus of a gross-up month are borne by the company, those of a netto month by the employee (the user's PPh Check sheet, 12-12-2026)
            $rows[] = ['b' => Q::add(Q::sub($c['bruto'], $gu['X'] ?? 0), $thr['amount']), 'X' => Q::n($gu['X'] ?? 0), 'C' => Q::add($gu ? $gu['N'] : $c['bruto'], $gu ? 0 : $thr['amount']),
                'iur' => Q::n($c['tkE']), 'own' => $gu ? Q::n(0) : Q::n($c['tkE']), 'w' => Q::add($c['pph'], $thr['tax']), 'irr' => $gu ? Q::n(0) : Q::n($thr['amount'])];
        }
        if (! $any) {
            return $x;
        }
        $thr = $this->data->thr($e['id'], $p, false, false);
        $rows[] = ['b' => Q::add($x['bruto'], $thr['amount']), 'X' => Q::n(0), 'C' => $up($method) ? $this->split($e['id'], $p, $x, $method)[1] : Q::add($x['bruto'], $thr['amount']),
            'iur' => $x['tkE'], 'own' => $up($method) ? Q::n(0) : $x['tkE'], 'w' => $thr['tax'], 'irr' => $up($method) ? Q::n(0) : Q::n($thr['amount'])];
        $sum = fn (string $k) => Q::add(0, ...array_column($rows, $k));
        $spt = $this->data->lastSpt($e['id']);
        $y = $this->data->tax->grossUpYear($sum('b'), $sum('C'), $sum('iur'), $sum('own'), $this->data->taxMonths($e, (int) $year, $first, $m, array_map(fn ($r) => Q::add($r['b'], $r['X']), $rows)), $x['ptkp'], $x['final']['reason'], $spt['net'], $spt['tax'], $sum('irr'), $this->data->mixYear($e['id'], $year, $first, $m));
        $paid = $sum('w');
        $this->addAllowance($x, Q::sub($y['X'], $sum('X')));
        $x['pph'] = Q::sub($y['tax'], $paid);
        $x['final'] = array_merge($x['final'], ['method' => $method, 'allowYear' => $y['X'], 'allowPaid' => $sum('X'), 'borneEmp' => $y['tC'], 'bruto' => Q::add($sum('b'), $y['X']),
            'bj' => Q::round($y['F']['bj']), 'neto' => Q::round($y['F']['neto']), 'netoTax' => Q::round($y['F']['net']), 'pkp' => $y['F']['pkp'], 'layers' => $y['F']['layers'],
            'tax' => Q::round($y['F']['tax']), 'prevNeto' => $spt['net'], 'prevTax' => $spt['tax'], 'taxDue' => $y['tax'], 'terPaid' => $paid, 'last' => $x['pph'], 'refund' => Q::cmp($x['pph'], 0) < 0]);
        $this->pay($x);

        return $x;
    }

    private function addAllowance(array &$x, BigRational $amount): void
    {
        $x['comp'][] = ['I52', $amount];
        foreach (['allow', 'gross', 'bruto'] as $k) {
            $x[$k] = Q::add($x[$k], $amount);
        }
    }

    /** @return array{0:BigRational, 1:BigRational} the income of which the company pays the tax, and the rest */
    private function split(int $id, string $p, array $x, string $method): array
    {
        if ($method === 'Gross Up') {
            return [$x['bruto'], Q::n(0)];
        }
        $codes = $this->data->grossUpItems($id, $p);
        // only taxable income is split (an item that is not taxed is in neither part)
        $taxed = $this->data->taxItems($id, $p);
        $own = in_array('BASIC', $codes, true) ? Q::n(0) : $x['basic'];
        foreach ($x['comp'] as [$code, $amount]) {
            $isTaxed = $taxed !== null ? isset($taxed[strtoupper((string) $code)]) : $this->data->item($code, 'pph21') !== 'Not taxable';
            $own = Q::pos($amount) && $isTaxed && $code !== 'I52' && ! in_array(strtoupper($code), $codes, true) ? Q::add($own, $amount) : $own;
        }

        return [Q::sub($x['bruto'], $own), $own];
    }
}
