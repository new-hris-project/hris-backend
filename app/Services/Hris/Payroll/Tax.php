<?php

namespace App\Services\Hris\Payroll;

use Brick\Math\BigRational;

/** PPh 21: the monthly rate (TER), the yearly calculation (Pasal 17) and the gross-up. All tables come from the masters. */
final class Tax
{
    /**
     * @param  array<int, array<string, mixed>>  $ter  rows of /pph_ter
     * @param  array<int, array<string, mixed>>  $layers  rows of /pph_pajak
     * @param  array<int, array<string, mixed>>  $ptkp  active rows of /ptkp
     * @param  array<string, mixed>  $job  the active row of /biaya_jabatan
     * @param  array<int, array<string, mixed>>  $severance  rows of /pph_pesangon
     * @param  array<string, mixed>  $policy  the PPh 21 Policy
     */
    public function __construct(private array $ter, private array $layers, private array $ptkp, private array $job, private array $severance, private array $policy)
    {
        $sort = fn (array $a, array $b) => Q::cmp($a['pendapatan_mulai'] ?? 0, $b['pendapatan_mulai'] ?? 0);
        usort($this->ter, $sort);
        usort($this->layers, $sort);
        usort($this->severance, $sort);
    }

    public static function category(string $status): string
    {
        return in_array($status, ['TK/0', 'TK/1', 'K/0'], true) ? 'A' : ($status === 'K/3' ? 'C' : 'B');
    }

    public function rate(string $category, mixed $gross): BigRational
    {
        $last = null;
        foreach ($this->ter as $r) {
            if (trim(preg_replace('/^TER\s*/i', '', (string) ($r['kode_ter'] ?? ''))) !== $category) {
                continue;
            }
            $last = $r;
            if (Q::cmp($gross, $r['pendapatan_mulai'] ?? 0) >= 0 && (Q::zero($r['pendapatan_akhir'] ?? 0) || Q::cmp($gross, $r['pendapatan_akhir']) <= 0)) {
                return Q::n($r['persentase'] ?? 0);
            }
        }

        return Q::n($last['persentase'] ?? 0);
    }

    /** Income without tax (PTKP) of a year. */
    public function free(string $status): BigRational
    {
        foreach ($this->ptkp as $r) {
            if (($r['jenis_ptkp'] ?? '') === $status) {
                return Q::zero($r['ptkp'] ?? 0) ? Q::n(54000000) : Q::n($r['ptkp']);
            }
        }
        $find = function (string $name, int $default): BigRational {
            foreach ($this->ptkp as $r) {
                if (stripos((string) ($r['jenis_ptkp'] ?? ''), $name) !== false) {
                    return Q::zero($r['ptkp'] ?? 0) ? Q::n($default) : Q::n($r['ptkp']);
                }
            }

            return Q::n($default);
        };
        preg_match('#^(TK|K)/(\d)#i', $status, $m);

        return Q::add($find('sendiri', 54000000), strtoupper($m[1] ?? 'TK') === 'K' ? $find('menikah', 4500000) : 0, Q::mul($m[2] ?? 0, $find('tanggungan', 4500000)));
    }

    /** @return array{tax:BigRational, layers:array} */
    public function progressive(mixed $income): array
    {
        return $this->through($this->layers, $income);
    }

    /** The final tax of severance pay. @return array{tax:BigRational, layers:array} */
    public function severance(mixed $amount): array
    {
        $rows = $this->severance ?: [['pendapatan_mulai' => 0, 'pendapatan_akhir' => 50000000, 'persentase' => 0], ['pendapatan_mulai' => 50000001, 'pendapatan_akhir' => 100000000, 'persentase' => 5],
            ['pendapatan_mulai' => 100000001, 'pendapatan_akhir' => 500000000, 'persentase' => 15], ['pendapatan_mulai' => 500000001, 'pendapatan_akhir' => 0, 'persentase' => 25]];
        $out = $this->through($rows, $amount);

        return ['tax' => Q::round($out['tax'])] + $out;
    }

    private function through(array $rows, mixed $income): array
    {
        $tax = $done = Q::n(0);
        $out = [];
        foreach ($rows as $r) {
            $left = Q::sub($income, $done);
            if (! Q::pos($left)) {
                break;
            }
            $low = Q::n($r['pendapatan_mulai'] ?? 0);
            $high = Q::zero($r['pendapatan_akhir'] ?? 0) ? Q::n('1000000000000000') : Q::n($r['pendapatan_akhir']);
            $width = Q::min($left, Q::add(Q::sub($high, $low), Q::zero($low) ? 0 : 1));
            $part = Q::pct($width, $r['persentase'] ?? 0);
            $tax = Q::add($tax, $part);
            $done = Q::add($done, $width);
            $out[] = ['w' => $width, 'rate' => Q::n($r['persentase'] ?? 0), 'tax' => $part];
        }

        return ['tax' => $tax, 'layers' => $out];
    }

    private function jobCost(mixed $gross, int $months): BigRational
    {
        return Q::min(Q::pct($gross, $this->job['persentase'] ?? 5), Q::mul($months, $this->job['maximum_biaya'] ?? 500000));
    }

    /**
     * The neto of the year. On a death all neto of this employer, THR and bonus included, is made a year: neto / months x 12; the neto of the
     * previous employer is added as it is (the user's sheet "PPh Meninggal dunia", 12-12-2026).
     */
    private static function annual(BigRational $net, int $count, string $reason): BigRational
    {
        return $reason === 'Death' && $count > 0 ? Q::mul(Q::div($net, $count), 12) : $net;
    }

    private function deathProrated(string $reason): bool
    {
        return $reason === 'Death' && ($this->policy['death_prorate'] ?? 'No') === 'Yes';
    }

    /**
     * The yearly calculation in the last month of an employee or in December. The last row is the month itself.
     *
     * @param  array<int, array{bruto:mixed, iur:mixed, ter:mixed}>  $months
     */
    public function yearly(array $months, int $count, string $status, string $reason, mixed $previousNet = 0, mixed $previousTax = 0): array
    {
        $sum = fn (string $k, array $rows) => Q::add(0, ...array_column($rows, $k));
        $gross = $sum('bruto', $months);
        $pension = $sum('iur', $months);
        // the job cost is not rounded, as the user's PPh sheets (12-12-2026)
        $cost = $this->jobCost($gross, $count);
        $net = Q::sub($gross, $cost, $pension);
        $forTax = Q::add(self::annual($net, $count, $reason), $previousNet);
        $free = $this->free($status);
        $taxable = Q::max(0, Q::mul(Q::floor(Q::div(Q::sub($forTax, $free), 1000)), 1000));
        $year = $this->progressive($taxable);
        $paid = $sum('ter', array_slice($months, 0, -1));
        // for a death without proration the rounded tax of the year is due
        $due = match (true) {
            $this->deathProrated($reason) => Q::sub(Q::mul(Q::div($year['tax'], 12), $count), $previousTax),
            $reason === 'Death' => Q::sub(Q::round($year['tax']), $previousTax),
            default => Q::sub($year['tax'], $previousTax),
        };
        $last = $reason === 'Death' && ! $this->deathProrated($reason) ? Q::round(Q::sub(Q::round($due), $paid)) : Q::round(Q::sub($due, $paid));

        return ['n' => $count, 'bruto' => $gross, 'bj' => Q::round($cost), 'iur' => $pension, 'neto' => Q::round($net), 'prevNeto' => Q::n($previousNet), 'netoTax' => Q::round($forTax), 'pt' => $free,
            'pkp' => $taxable, 'tax' => Q::round($year['tax']), 'layers' => $year['layers'], 'prevTax' => Q::n($previousTax), 'taxDue' => Q::round($due), 'terPaid' => $paid,
            'last' => $last, 'refund' => Q::cmp($last, 0) < 0];
    }

    /** The company pays the tax of $up; the employee pays the tax of $own. @return array{G:BigRational, N:BigRational, X:BigRational, tG:BigRational, tN:BigRational, rate:BigRational} */
    public function grossUpMonth(string $status, mixed $up, mixed $own): array
    {
        $category = self::category($status);
        $tax = fn (mixed $g) => Q::round(Q::pct($g, $this->rate($category, $g)));
        $ownTax = $tax($own);
        $x = Q::max(0, $this->settle(fn (BigRational $x) => Q::sub($tax(Q::add($up, $x)), $ownTax)));
        // two allowances next to each other can both be exact (the rounded tax moves with them): the exact formula decides,
        // rate x income / (1 - rate) rounded, as Blue (the user, 03-12-2026)
        $x = Q::round($x);
        $r = Q::div($this->rate($category, Q::add($up, $x)), 100);
        if (Q::cmp($r, 1) < 0) {
            $exact = Q::round(Q::div(Q::sub(Q::mul($r, $up), $ownTax), Q::sub(1, $r)));
            if (Q::cmp($exact, $x) !== 0 && Q::cmp(Q::sub($tax(Q::add($up, $exact)), $ownTax), $exact) === 0) {
                $x = $exact;
            }
        }
        $all = Q::add($up, $x);

        return ['G' => Q::n($up), 'N' => Q::n($own), 'X' => Q::round($x), 'tG' => $tax($all), 'tN' => $ownTax, 'rate' => $this->rate($category, $all)];
    }

    /**
     * The allowance of the whole year. $gross is without the allowance; $own is the income of which the employee pays the tax.
     * $ownIrregular: THR and bonus of the months in which the employee pays the tax (in $gross and in $own). As the user's sheet
     * "PPh - Check (Metode 1-6 Grossup, 7-12 Netto)" (12-12-2026): the allowance is the tax of the gross-up side minus the tax of the
     * netto side, both without that THR and bonus; the tax of the year takes all income and the allowance.
     */
    public function grossUpYear(mixed $gross, mixed $own, mixed $pension, mixed $ownPension, int $count, string $status, string $reason, mixed $previousNet = 0, mixed $previousTax = 0, mixed $ownIrregular = 0, bool $mixItems = false): array
    {
        // $exact: the taxable income is not rounded down to thousands (only to find where the gross-up of the rounded tax starts)
        $year = function (mixed $g, mixed $pension, bool $exact = false) use ($count, $status, $reason, $previousNet): array {
            $cost = $this->jobCost($g, $count);
            $net = Q::sub($g, $cost, $pension);
            // the neto of the previous employer (Last SPT) counts for the year, as in yearly()
            $forTax = Q::add(self::annual($net, $count, $reason), $previousNet);
            $taxable = Q::sub($forTax, $this->free($status));
            $taxable = Q::max(0, $exact ? $taxable : Q::mul(Q::floor(Q::div($taxable, 1000)), 1000));
            $p = $this->progressive($taxable);

            return ['bj' => $cost, 'neto' => $net, 'net' => $forTax, 'pkp' => $taxable, 'layers' => $p['layers'],
                'tax' => $this->deathProrated($reason) ? Q::mul(Q::div($p['tax'], 12), $count) : $p['tax']];
        };
        if ($mixItems) {
            // sheet "PPh - Pajak Mix - Untuk karyawan dengan salary component mix" (Revise THR), column Gross Up: the allowance of the
            // year is the PPh of the gross-up income alone, with its own job cost, PTKP and all the pension, grossed up (AM17 = AM41);
            // column Mix: the PPh of all income with it, less what was withheld (the user, 14-12-2026; Proint December 2026 agrees)
            $base = Q::max(0, Q::sub($gross, $own));
            $x = Q::max(0, $this->settleYear(fn (BigRational $x, bool $exact) => $year(Q::add($base, $x), $pension, $exact)['tax']));
            $final = $year(Q::add($gross, $x), $pension);

            return ['X' => Q::round($x), 'tC' => Q::round(Q::max(0, Q::sub($final['tax'], $x))), 'F' => $final, 'tax' => Q::round(Q::sub($final['tax'], $previousTax))];
        }
        // sheet "PPh - Check (Metode 1-6 Grossup, 7-12 Netto) - untuk yg ubah metode ditgh tahun": all income less the netto column
        $own = Q::sub($own, $ownIrregular);
        $ownTax = Q::pos($own) ? $year($own, $ownPension)['tax'] : Q::n(0);
        $side = Q::sub($gross, $ownIrregular);
        $x = Q::max(0, $this->settleYear(fn (BigRational $x, bool $exact) => Q::sub($year(Q::add($side, $x), $pension, $exact)['tax'], $ownTax)));
        $final = $year(Q::add($gross, $x), $pension);

        // the PPh 21 of the previous employer (Last SPT) was paid there
        return ['X' => Q::round($x), 'tC' => Q::round($ownTax), 'F' => $final, 'tax' => Q::round(Q::sub($final['tax'], $previousTax))];
    }

    /**
     * The allowance of the year. The taxable income is rounded down to thousands, so two allowances next to each other can both be
     * exact (example: 1,497,209,450 and 1,497,209,800, PKP 5,152,027,000 and 5,152,028,000). The user's sheet "ini.xlsx" column AM
     * (Gross Up) and Proint take the larger one (the user, 15-12-2026): start above the allowance of the tax without the rounding,
     * which no exact allowance passes, and go down to the first exact one. $f(x, exact) is the tax for the allowance x.
     */
    private function settleYear(callable $f): BigRational
    {
        $top = Q::add($this->settle(fn (BigRational $x) => $f($x, true)), 1000);

        return $this->settle(fn (BigRational $x) => $f($x, false), $top);
    }

    /** Repeats until the result does not change any more (less than 0.5), from $start (0 when not given). */
    private function settle(callable $f, mixed $start = 0): BigRational
    {
        $x = Q::n($start);
        for ($i = 0; $i < 200; $i++) {
            $y = $f($x);
            if (Q::cmp(Q::sub($y, $x)->abs(), '0.5') < 0) {
                return $y;
            }
            $x = $y;
        }

        return $x;
    }
}
