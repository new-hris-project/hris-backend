<?php

namespace Tests\Unit;

use App\Services\Hris\Payroll\Tax;
use PHPUnit\Framework\TestCase;

/** THR and bonus are irregular income in the yearly tax (the user, 12-12-2026) */
class TaxIrregularTest extends TestCase
{
    private function tax(): Tax
    {
        return new Tax([], [['pendapatan_mulai' => 0, 'pendapatan_akhir' => 60000000, 'persentase' => 5], ['pendapatan_mulai' => 60000001, 'pendapatan_akhir' => 250000000, 'persentase' => 15]],
            [['jenis_ptkp' => 'TK/0', 'ptkp' => 54000000]], ['persentase' => 5, 'maximum_biaya' => 500000], [], []);
    }

    public function test_a_death_makes_only_the_regular_income_a_year(): void
    {
        // three months of 10,000,000 and a THR of 10,000,000 in the last month
        $months = [['bruto' => 10000000, 'iur' => 0, 'ter' => 0], ['bruto' => 10000000, 'iur' => 0, 'ter' => 0], ['bruto' => 20000000, 'iur' => 0, 'ter' => 0, 'irr' => 10000000]];
        $f = $this->tax()->yearly($months, 3, 'TK/0', 'Death');
        // cost 1,500,000 (maximum); neto 38,500,000; irregular neto 10,000,000 - 1,500,000 x 1/4 = 9,625,000;
        // regular 28,875,000 / 3 x 12 = 115,500,000; with the irregular neto 125,125,000
        $this->assertSame('125125000', (string) $f['netoTax']);
        $this->assertSame('10000000', (string) $f['irr']);
    }

    public function test_a_resign_takes_the_thr_once_in_the_year(): void
    {
        $months = [['bruto' => 10000000, 'iur' => 0, 'ter' => 0], ['bruto' => 20000000, 'iur' => 0, 'ter' => 0, 'irr' => 10000000]];
        $f = $this->tax()->yearly($months, 2, 'TK/0', 'Resign');
        // 30,000,000 - cost 1,000,000 = 29,000,000: not made a year
        $this->assertSame('29000000', (string) $f['netoTax']);
    }
}
