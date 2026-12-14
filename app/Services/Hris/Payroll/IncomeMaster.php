<?php

namespace App\Services\Hris\Payroll;

use Brick\Math\BigRational;

/**
 * PPh-21 Income Master (the user, 11-12-2026: as the old HRIS): income of months that the payroll of HRIS did not pay, per PPh
 * item of the 1721-A1 and per method. An Approved month is taxed like a payroll month: TER in a month, Netto or Gross Up (the
 * Tunjangan PPh, item 02, is calculated), and it counts for the yearly tax in December or the termination month.
 */
class IncomeMaster
{
    public const COLLECTION = '/pph_income_monthly';

    /** the PPh items that are entered; 02 is calculated */
    public const INPUT = ['01', '02', '03', '04', '05', '06', '07', '10'];

    public const CALCULATED = ['02'];

    /** the items of the bruto (1-7 without 02) and the pension paid by the employee (10) */
    public const BRUTO = ['01', '03', '04', '05', '06', '07'];

    public const PENSION = '10';

    /**
     * @param  array{netto?:array<string,array<int,?int>>, gross?:array<string,array<int,?int>>}  $f
     * @return array<string, array{netto:array<string,int>, gross:array<string,int>}> month (YYYY-MM) => amounts per item
     */
    public static function byMonth(array $f, string $year): array
    {
        $out = [];
        foreach (['netto', 'gross'] as $k) {
            foreach ($f[$k] ?? [] as $code => $row) {
                foreach ((array) $row as $i => $v) {
                    if ($v !== null && $v !== '' && $i >= 0 && $i < 12) {
                        $p = sprintf('%s-%02d', $year, $i + 1);
                        $out[$p] ??= ['netto' => [], 'gross' => []];
                        $out[$p][$k][(string) $code] = (int) $v;
                    }
                }
            }
        }
        ksort($out);

        return $out;
    }

    /**
     * The KPP of each month with an amount (the user, 14-12-2026): the KPP of the month ('kpps', month 01..12 => code), else the
     * KPP of the record (a record saved before 14-12-2026 has only that one).
     *
     * @return array<string, string> month (YYYY-MM) => KPP code
     */
    public static function kpps(array $f, string $year): array
    {
        $own = (array) ($f['kpps'] ?? []);
        $out = [];
        foreach (array_keys(self::byMonth($f, $year)) as $p) {
            $out[$p] = trim((string) ($own[substr($p, 5, 2)] ?? '')) ?: (string) ($f['kpp'] ?? '');
        }

        return $out;
    }

    /**
     * The tax of one month as a payroll result: bruto (with the Tunjangan PPh), the pension of the employee (tkE), the TER
     * PPh 21 and, with Gross Up, the allowance as the payroll keeps it (gu).
     *
     * @param  array{netto:array<string,int>, gross:array<string,int>}  $m
     */
    public static function month(Tax $tax, string $status, array $m): array
    {
        $sum = fn (string $k) => Q::add(0, ...array_map(fn ($c) => $m[$k][$c] ?? 0, self::BRUTO));
        $n = $sum('netto');
        $g = $sum('gross');
        $iur = Q::add($m['netto'][self::PENSION] ?? 0, $m['gross'][self::PENSION] ?? 0);
        $out = ['tkE' => $iur, 'basic' => Q::n(0), 'income' => true];
        if (Q::pos($g)) {
            $r = $tax->grossUpMonth($status, $g, $n);
            $bruto = Q::add($n, $g, $r['X']);

            return $out + ['bruto' => $bruto, 'gross' => $bruto, 'pph' => $r['tG'], 'rate' => Q::round($r['rate'], 2), 'cat' => Tax::category($status),
                'gu' => ['m' => 'Income Master'] + $r];
        }
        $cat = Tax::category($status);
        $rate = $tax->rate($cat, $n);

        return $out + ['bruto' => $n, 'gross' => $n, 'pph' => Q::round(Q::pct($n, $rate)), 'rate' => $rate, 'cat' => $cat];
    }

    /** @return BigRational the Tunjangan PPh (02) of a month */
    public static function allowance(array $month): BigRational
    {
        return Q::n($month['gu']['X'] ?? 0);
    }
}
